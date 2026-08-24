<?php
require 'conexion.php';
require 'auth.php';

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function normalizarSucursalInfra($valor) {
    $txt = mb_strtolower(trim((string)$valor), 'UTF-8');
    $txt = str_replace(
        ['á','é','í','ó','ú','ñ','ü','Á','É','Í','Ó','Ú','Ñ','Ü'],
        ['a','e','i','o','u','n','u','a','e','i','o','u','n','u'],
        $txt
    );
    $txt = preg_replace('/[^a-z0-9 ]+/u', ' ', $txt);
    $txt = trim(preg_replace('/\s+/', ' ', $txt));
    /* Nombres distintos para la misma sucursal: en equipos la casa matriz está
       cargada como "Santa Rosa" (por la dirección), en usuarios como
       "Casa Matriz" y en la tabla `sucursales` como "Santiago". Las tres son la
       misma y se tratan como una sola.

       Sin la línea de "santiago" la ficha de esa sucursal salía casi vacía: la
       lista de sucursales viene de la tabla, que dice "Santiago", y así no
       calzaban los 239 usuarios ni los 93 equipos que están cargados con los
       otros dos nombres. */
    $mismasSucursales = [
        'santa rosa' => 'casa matriz',
        'santiago'   => 'casa matriz',
    ];
    return $mismasSucursales[$txt] ?? $txt;
}

function datoInfra($valor, $fallback = 'Sin registrar') {
    $valor = trim((string)($valor ?? ''));
    if ($valor === '' || strtoupper($valor) === 'NULL' || strtoupper($valor) === 'N/A') return $fallback;
    return $valor;
}

function fechaInfra($valor, $fallback = 'Sin registrar') {
    $valor = trim((string)($valor ?? ''));
    if ($valor === '' || $valor === '0000-00-00' || strtoupper($valor) === 'NULL') return $fallback;
    $ts = strtotime($valor);
    return $ts ? date('d-m-Y', $ts) : $valor;
}

/* Las claves de las cámaras se guardan cifradas en su maestro (camaras.php).
   Van acá arriba porque el guardado de la tarjeta de cámaras las usa, y una
   función declarada dentro de un if no está disponible antes de su línea. */
if (!function_exists('claveCredencialCamara')) {
    function claveCredencialCamara() {
        $raw = getenv('CAMARAS_SECRET_KEY');
        if (!$raw) $raw = 'CAMBIAR_ESTA_CLAVE_LOCAL_TRECK_CAMARAS_2026';
        return hash('sha256', $raw, true);
    }
}
if (!function_exists('cifrarClaveCamara')) {
    function cifrarClaveCamara($texto) {
        $texto = (string)($texto ?? '');
        if ($texto === '') return '';
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($texto, 'AES-256-CBC', claveCredencialCamara(), OPENSSL_RAW_DATA, $iv);
        if ($cipher === false) return '';
        return base64_encode($iv) . '::' . base64_encode($cipher);
    }
}
if (!function_exists('descifrarClaveCamara')) {
    function descifrarClaveCamara($textoCifrado) {
        $textoCifrado = trim((string)($textoCifrado ?? ''));
        if ($textoCifrado === '' || strpos($textoCifrado, '::') === false) return '';
        [$ivB64, $cipherB64] = explode('::', $textoCifrado, 2);
        $iv = base64_decode($ivB64, true);
        $cipher = base64_decode($cipherB64, true);
        if ($iv === false || $cipher === false || strlen($iv) !== 16) return '';
        $plain = openssl_decrypt($cipher, 'AES-256-CBC', claveCredencialCamara(), OPENSSL_RAW_DATA, $iv);
        return $plain === false ? '' : $plain;
    }
}

function estadoEquipoCategoria($estado, $inactivo) {
    $estado = normalizarSucursalInfra($estado);
    if ((int)$inactivo === 1) return 'cambio';
    if (strpos($estado, 'repar') !== false || strpos($estado, 'mantencion') !== false) return 'reparacion';
    if (strpos($estado, 'cambio') !== false || strpos($estado, 'malo') !== false || strpos($estado, 'baja') !== false) return 'cambio';
    return 'bueno';
}

function cargarTodo(PDO $pdo, $sql) {
    try {
        return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

$pdo->exec("
    CREATE TABLE IF NOT EXISTS sucursales_infra_admin (
        sucursal VARCHAR(150) NOT NULL PRIMARY KEY,
        data_json LONGTEXT NULL,
        actualizado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

function infraAdminLeer(PDO $pdo, $sucursal) {
    $stmt = $pdo->prepare("SELECT data_json FROM sucursales_infra_admin WHERE sucursal = ? LIMIT 1");
    $stmt->execute([$sucursal]);
    $raw = $stmt->fetchColumn();
    $data = $raw ? json_decode((string)$raw, true) : [];
    return is_array($data) ? $data : [];
}

function infraAdminValor(array $data, $campo, $fallback = 'Sin registrar') {
    $valor = trim((string)($data[$campo] ?? ''));
    return $valor !== '' ? $valor : $fallback;
}

function infraAdminColeccion(array $data, $campo, array $fallback = []) {
    if (array_key_exists($campo, $data) && is_array($data[$campo])) {
        return array_values(array_filter($data[$campo], 'is_array'));
    }
    return $fallback;
}

function valorInfraUtil($valor) {
    $valor = normalizarSucursalInfra($valor);
    return $valor !== '' && !in_array($valor, ['sin registrar', 'n a', 'null'], true);
}

function clasificarEquipoInfra(array $equipo) {
    $tipo = normalizarSucursalInfra($equipo['tipo_equipo'] ?? '');
    $nombre = normalizarSucursalInfra($equipo['nombre_equipo'] ?? '');
    if (
        strpos($tipo, 'notebook') !== false ||
        strpos($tipo, 'laptop') !== false ||
        preg_match('/(^| )nb( |$)/', $tipo . ' ' . $nombre)
    ) {
        return 'notebook';
    }
    return 'computador';
}

function filtrarItemsInfra(array $items) {
    return array_values(array_filter($items, function($item) {
        if (!is_array($item)) return false;
        foreach ($item as $valor) {
            if (valorInfraUtil($valor)) return true;
        }
        return false;
    }));
}

/* Dibuja un listado de items con el mismo diseño de la tarjeta de Internet:
   una cabecera con los nombres de columna y una fila por elemento. Se agregan
   y se quitan desde el maestro (botón Editar). */
/*
   $claseExtra sirve para las listas largas: se le pasa una clase con alto máximo y
   scroll, y $visibles = total, así se ven todas dentro de la caja y no queda el
   "+46 más" a medio camino, que no se sabía si había más o si estaba cortado.
*/
function renderListaInfra(array $items, array $columnas, $vacio, $visibles = 3, string $claseExtra = '') {
    $grid = 'grid-template-columns:' . implode(' ', array_map(function($col) {
        return $col['ancho'] ?? '1fr';
    }, $columnas));
    $total = count($items);
    echo '<div class="resource-list item-list' . ($claseExtra !== '' ? ' ' . $claseExtra : '') . '" data-resource-list>';
    if ($items) {
        echo '<div class="item-table-head" style="' . $grid . '" aria-hidden="true">';
        foreach ($columnas as $col) echo '<span>' . h($col['label']) . '</span>';
        echo '</div>';
    }
    foreach ($items as $idx => $item) {
        echo '<div class="resource-row item-row' . ($idx >= $visibles ? ' resource-extra' : '') . '" style="' . $grid . '">';
        foreach ($columnas as $col) {
            $valor = trim((string)($item[$col['key']] ?? ''));
            if (($col['formato'] ?? '') === 'money') $valor = moneyInfra($valor);
            /* Una columna puede traer su celda ya armada (un botón, un enlace).
               En ese caso el contenido viene listo y no se vuelve a escapar. */
            if (!empty($col['html'])) {
                echo '<div class="item-field"><span>' . h($col['label']) . '</span>'
                    . ($valor !== '' ? $valor : '<b class="vacio">' . h($col['fallback'] ?? '—') . '</b>')
                    . '</div>';
                continue;
            }
            $vacioCampo = !valorInfraUtil($valor);
            echo '<div class="item-field"><span>' . h($col['label']) . '</span>'
                . '<b' . ($vacioCampo ? ' class="vacio"' : '') . '>'
                . h($vacioCampo ? ($col['fallback'] ?? '—') : $valor)
                . '</b></div>';
        }
        echo '</div>';
    }
    if (!$items) echo '<div class="empty-compact">' . h($vacio) . '</div>';
    if ($total > $visibles) echo '<div class="resource-more">+ ' . ($total - $visibles) . ' m&aacute;s</div>';
    echo '</div>';
}

/*
   LOS EQUIPOS DE RED, IGUAL QUE EN EL INVENTARIO
   Esta tarjeta no arma su propia versión de los datos: muestra las mismas filas de
   redes_equipos, con las mismas columnas y el mismo aspecto que el Inventario de
   Red. Así lo que se ve en la sucursal y lo que se ve en el inventario dicen lo
   mismo, y se edita en un solo lugar: el inventario.
*/
function renderGrillaRedInfra(array $equipos, string $urlInventario) {
    if (!$equipos) {
        echo '<div class="empty-compact">Sin equipos de red cargados en el inventario para esta sucursal.</div>';
        return;
    }
    $vacio = '<span class="vacio-red">&mdash;</span>';
    echo '<div class="grilla-red-scroll"><table class="grilla-red"><thead><tr>'
       . '<th class="col-n">#</th><th>Nombre</th><th>Tipo</th><th>Modelo</th>'
       . '<th>IP de gesti&oacute;n</th><th>N&deg; de serie</th><th>Versi&oacute;n</th><th>Observaciones</th>'
       . '</tr></thead><tbody>';

    $n = 0;
    foreach ($equipos as $eq) {
        $n++;
        $nombre = trim((string)($eq['nombre'] ?? ''));
        $tipo   = trim((string)($eq['tipo_equipo'] ?? ''));
        $modelo = preg_replace('/\s+/', ' ', trim(((string)($eq['marca'] ?? '')) . ' ' . ((string)($eq['modelo'] ?? ''))));
        $ip     = trim((string)($eq['ip_gestion'] ?? ''));
        $serie  = trim((string)($eq['numero_serie'] ?? ''));
        $fw     = trim((string)($eq['firmware'] ?? ''));
        $obs    = trim((string)($eq['observaciones'] ?? ''));
        $url    = trim((string)($eq['url_acceso'] ?? ''));
        $nivel  = (int)($eq['nivel'] ?? 4);

        /* La dirección de acceso se muestra y se puede apretar, igual que en el
           inventario: sin el https:// adelante, que ocupa y no aporta. */
        $celdaObs = $vacio;
        if ($url !== '') {
            $urlIr = preg_match('#^https?://#i', $url) ? $url : 'https://' . $url;
            $celdaObs = '<a class="link-red-infra" href="' . h($urlIr) . '" target="_blank" rel="noopener" title="'
                      . h($urlIr) . '">' . h(preg_replace('#^https?://#i', '', $url)) . '</a>'
                      . ($obs !== '' ? ' <span class="obs-extra-red">' . h($obs) . '</span>' : '');
        } elseif ($obs !== '') {
            $celdaObs = h($obs);
        }

        echo '<tr class="nivel-red-' . $nivel . '">'
           . '<td class="col-n">' . $n . '</td>'
           . '<td title="' . h($nombre) . '">' . ($nombre !== '' ? '<b>' . h($nombre) . '</b>' : $vacio) . '</td>'
           . '<td title="' . h($tipo) . '">' . ($tipo !== '' ? h($tipo) : $vacio) . '</td>'
           . '<td title="' . h($modelo) . '">' . ($modelo !== '' ? h($modelo) : $vacio) . '</td>'
           . '<td class="mono-red">' . ($ip !== '' ? h($ip) : $vacio) . '</td>'
           . '<td class="mono-red" title="' . h($serie) . '">' . ($serie !== '' ? h($serie) : $vacio) . '</td>'
           . '<td class="mono-red">' . ($fw !== '' ? h($fw) : $vacio) . '</td>'
           . '<td title="' . h(trim($url . ' ' . $obs)) . '">' . $celdaObs . '</td>'
           . '</tr>';
    }
    echo '</tbody></table></div>';
    echo '<p class="nota-red">Estos equipos vienen del <a href="' . h($urlInventario) . '">Inventario de Red</a>. '
       . 'Ahí se agregan, se editan y se les cambia la clave o la versión: acá se ven, para no tener el mismo dato en dos partes.</p>';
}

/* Monto en formato chileno: $13.000.000. Acepta lo que sea que esté guardado. */
function moneyInfra($valor) {
    $digitos = preg_replace('/\D+/', '', (string)$valor);
    if ($digitos === '' || $digitos === null) return '';
    return '$' . number_format((float)$digitos, 0, ',', '.');
}

/* Un PC está ocupado si tiene un usuario activo de la sucursal o si su ficha
   nombra a alguien que no está bloqueado. Si su persona quedó bloqueada, el
   equipo se considera liberado. */
function pcOcupadoInfra(array $fila, array $bloqueadosPorNombre) {
    if (!empty($fila['usuario'])) return true;
    $asignado = trim((string)($fila['equipo']['usuario_asignado'] ?? ''));
    if ($asignado === '') return false;
    return !isset($bloqueadosPorNombre[normalizarSucursalInfra($asignado)]);
}

/* Código de sucursal del nombre del equipo. El formato es
   "código - área - iniciales - tipo" (13-INF-IH-NB) y el código puede ser
   número (10) o letras (UY, PE). */
function prefijoEquipoInfra($nombreEquipo) {
    if (!preg_match('/^\s*([A-Za-z0-9]{1,3})\s*-/', (string)$nombreEquipo, $m)) return '';
    $prefijo = strtoupper($m[1]);
    return ctype_digit($prefijo) ? (string)(int)$prefijo : $prefijo;
}

/* Hay equipos cuyo nombre no es un nombre de PC sino una nota de que salió del
   inventario ("Eliminado", "Descontinuado"). Esos no se muestran en la
   sucursal. Un PC de verdad lleva su código (41-DAVIDR-NB) y se sigue
   mostrando aunque le falte el usuario. */
function equipoFueraDeInventarioInfra($nombreEquipo) {
    $nombre = normalizarSucursalInfra($nombreEquipo);
    if ($nombre === '') return false;
    // Si tiene el código de sucursal al principio es un PC, no una nota.
    if (prefijoEquipoInfra($nombreEquipo) !== '') return false;
    $notas = [
        'eliminado', 'eliminar', 'equipo malo', 'equipo antiguo', 'descontinuado',
        'guardado', 'pendiente devolver', 'dado de baja', 'baja', 'desecho',
    ];
    return in_array($nombre, $notas, true);
}

/* "¿PC funcionando? No" en el maestro de equipos (columna inactivo): ese equipo
   sale del inventario de la sucursal. */
function equipoInactivoInfra($inactivo) {
    $valor = strtolower(trim((string)($inactivo ?? '')));
    return in_array($valor, ['si', 'sí', 's', 'y', '1', 'true', 'inactivo'], true);
}

/* Cuántos puntos malos hay en un listado: se suma la columna "malos". */
function sumaMalosInfra($filas) {
    $total = 0;
    if (!is_array($filas)) return 0;
    foreach ($filas as $fila) {
        if (!is_array($fila)) continue;
        $total += (int)preg_replace('/\D+/', '', (string)($fila['malos'] ?? ''));
    }
    return $total;
}

/* Columnas que el usuario agregó a mano a una planilla. */
function columnasPropiasInfra(array $data, $clave) {
    $columnas = [];
    if (!isset($data[$clave]) || !is_array($data[$clave])) return $columnas;
    foreach ($data[$clave] as $id => $nombre) {
        $id = preg_replace('/[^a-z0-9_]+/', '', strtolower((string)$id));
        $nombre = trim((string)$nombre);
        if ($id !== '' && $nombre !== '') $columnas[$id] = $nombre;
    }
    return $columnas;
}

function resumenItemInfra(array $valores, $fallback = 'Sin detalles') {
    $limpios = [];
    foreach ($valores as $valor) {
        $valor = trim((string)$valor);
        if (valorInfraUtil($valor)) $limpios[] = $valor;
    }
    return $limpios ? implode(' · ', $limpios) : $fallback;
}

function rawItemInfra($valor) {
    return valorInfraUtil($valor) ? trim((string)$valor) : '';
}

function renderEditorInfraInline($seccion, $sucursal, $action = 'save_infra_admin') {
    ?>
    <form class="infra-inline-form infra-section-<?= h($seccion) ?>" method="POST" action="sucursales_infra.php" data-infra-inline-form>
        <input type="hidden" name="action" value="<?= h($action) ?>">
        <input type="hidden" name="sucursal" value="<?= h($sucursal) ?>">
        <input type="hidden" name="section" value="<?= h($seccion) ?>">
        <div class="infra-inline-fields"></div>
        <div class="infra-planilla" data-planilla></div>
    </form>
    <?php
}

$camposInfraAdmin = [
    'datos' => ['encargado', 'estado', 'direccion', 'ultima_revision'],
    'internet' => [],
    'red' => [
        'switches',
        'bocas',
        'puntos_red_no_operativos',
        'puntos_electricos_no_operativos',
        'red_requerimiento',
    ],
    'impresion' => ['impresion_problemas', 'impresion_requerimiento'],
    'wifi' => ['wifi_problemas', 'wifi_requerimiento'],
    'camaras' => ['camaras_total', 'camaras_malas', 'camaras_problemas', 'camaras_requerimiento'],
    'observaciones' => ['observaciones'],
    'ups' => [],
];

$camposInformePorSeccion = [
    'red' => [
        'puntos_red_no_operativos',
        'puntos_electricos_no_operativos',
        'red_requerimiento',
    ],
    'impresion' => ['impresion_problemas', 'impresion_requerimiento'],
    'wifi' => ['wifi_problemas', 'wifi_requerimiento'],
    'camaras' => ['camaras_problemas', 'camaras_requerimiento'],
    'observaciones' => ['observaciones'],
];

$coleccionesInfraAdmin = [
    /* "requiere": campos que hacen que la fila exista. Lo que no está ahí
       (típicamente el estado, que siempre trae un valor elegido) no alcanza
       para guardar una fila en blanco. */
    'internet' => [
        'key' => 'internet_items',
        'fields' => ['nombre', 'tipo', 'proveedor', 'velocidad', 'costo'],
        'requiere' => ['nombre', 'proveedor', 'velocidad', 'costo'],
        // El costo se guarda como número limpio; el $ y los puntos son del formato.
        'formatos' => ['costo' => 'money'],
    ],
    /* Una sección puede tener más de un listado. */
    'red' => [
        [
            'key' => 'red_items',
            'fields' => ['tipo', 'tipo_otro', 'modelo', 'bocas', 'estado'],
            'requiere' => ['tipo', 'modelo', 'bocas'],
            // Si el tipo es "Otro", se guarda el nombre que se escribió al lado.
            'combinar' => ['tipo' => 'tipo_otro'],
            // El usuario puede agregar sus propias columnas a esta planilla.
            'columnasKey' => 'red_columnas',
        ],
        [
            'key' => 'puntos_red_items',
            'fields' => ['totales', 'malos', 'buenos'],
            'columnasKey' => 'puntos_red_columnas',
        ],
        [
            'key' => 'puntos_electricos_items',
            'fields' => ['totales', 'malos', 'buenos'],
            'columnasKey' => 'puntos_electricos_columnas',
        ],
    ],
    'wifi' => [
        'key' => 'wifi_items',
        'fields' => ['ubicacion', 'modelo', 'cantidad', 'estado'],
        'requiere' => ['ubicacion', 'modelo', 'cantidad'],
    ],
    /* Las cámaras no se guardan en el JSON de la sucursal: viven en su maestro
       (camaras.php) y esta tarjeta escribe directo allá. */
    'impresion' => [
        'key' => 'impresion_items',
        'fields' => ['nombre', 'tipo', 'ubicacion', 'estado', 'ip', 'fecha_compra', 'vida_util'],
    ],
    'ups' => [
        'key' => 'ups_items',
        'fields' => ['nombre', 'modelo', 'ubicacion', 'respaldo', 'equipos_protegidos', 'estado'],
    ],
];

$camposInformeSucursal = [
    'fecha_visita',
    'preparado_por',
    'pc_problemas',
    'pc_perifericos',
    'pc_requerimiento',
    'puntos_red_total',
    'puntos_red_no_operativos',
    'puntos_electricos_total',
    'puntos_electricos_no_operativos',
    'red_requerimiento',
    'wifi_requerimiento',
    'impresion_problemas',
    'impresion_requerimiento',
    'impresion_justificacion',
    'impresion_insumos',
    'impresion_respaldo',
    'impresion_escaner',
    'pocket_total',
    'pocket_operativas',
    'pocket_danadas',
    'pocket_utilizacion',
    'conclusion_computacion',
    'conclusion_red',
    'conclusion_wifi',
    'conclusion_impresion',
];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'save_sucursal_pc_revision') {
    if (function_exists('bloquearSiNoAdmin')) bloquearSiNoAdmin();

    $sucursalPost = trim((string)($_POST['sucursal'] ?? ''));
    $revisionesPost = $_POST['pc_revision'] ?? [];
    $pcExcluirPost = $_POST['pc_excluir'] ?? [];
    $pcExtraIdsPost = $_POST['pc_extra_id'] ?? [];
    $pcExtraNombresPost = $_POST['pc_extra_nombre'] ?? [];
    $pcExtraCargosPost = $_POST['pc_extra_cargo'] ?? [];
    $pcExtraTiposPost = $_POST['pc_extra_tipo'] ?? [];
    $pcExtraRevisionesPost = $_POST['pc_extra_revision'] ?? [];
    $estadosPermitidos = ['sin_revisar', 'sin_cambio', 'mantencion', 'cambio'];
    $tiposPcPermitidos = ['computador', 'notebook'];

    if ($sucursalPost !== '' && is_array($revisionesPost)) {
        $revisionesLimpias = [];
        $pcExcluidosLimpios = [];
        $pcExtrasLimpios = [];
        $stmtUsuarioActivo = $pdo->prepare("
            SELECT sucursal
            FROM usuarios
            WHERE rut = ?
              AND (bloqueado IS NULL OR TRIM(bloqueado) = '' OR LOWER(TRIM(bloqueado)) IN ('no', '0', 'activo'))
            LIMIT 1
        ");

        foreach (array_slice($revisionesPost, 0, 200, true) as $rutPost => $estadoPost) {
            $rut = trim((string)$rutPost);
            $estado = trim((string)$estadoPost);
            if ($rut === '' || !in_array($estado, $estadosPermitidos, true)) continue;

            $stmtUsuarioActivo->execute([$rut]);
            $sucursalUsuario = $stmtUsuarioActivo->fetchColumn();
            if ($sucursalUsuario === false || normalizarSucursalInfra($sucursalUsuario) !== normalizarSucursalInfra($sucursalPost)) continue;
            $revisionesLimpias[$rut] = $estado;
        }

        if (is_array($pcExcluirPost)) {
            foreach (array_slice($pcExcluirPost, 0, 300) as $rutExcluirPost) {
                $rutExcluir = trim((string)$rutExcluirPost);
                if ($rutExcluir === '') continue;
                $stmtUsuarioActivo->execute([$rutExcluir]);
                $sucursalUsuario = $stmtUsuarioActivo->fetchColumn();
                if ($sucursalUsuario === false || normalizarSucursalInfra($sucursalUsuario) !== normalizarSucursalInfra($sucursalPost)) continue;
                $pcExcluidosLimpios[$rutExcluir] = true;
                unset($revisionesLimpias[$rutExcluir]);
            }
        }

        if (is_array($pcExtraIdsPost) && is_array($pcExtraNombresPost)) {
            $totalExtras = min(count($pcExtraNombresPost), 80);
            for ($i = 0; $i < $totalExtras; $i++) {
                $nombreExtra = mb_substr(trim((string)($pcExtraNombresPost[$i] ?? '')), 0, 120, 'UTF-8');
                if ($nombreExtra === '') continue;
                $idExtra = preg_replace('/[^a-zA-Z0-9_-]+/', '', (string)($pcExtraIdsPost[$i] ?? ''));
                if ($idExtra === '') $idExtra = 'extra_' . substr(sha1($nombreExtra . '|' . $i), 0, 12);
                $revisionExtra = trim((string)($pcExtraRevisionesPost[$i] ?? 'sin_revisar'));
                if (!in_array($revisionExtra, $estadosPermitidos, true)) $revisionExtra = 'sin_revisar';
                $tipoExtra = trim((string)($pcExtraTiposPost[$i] ?? 'computador'));
                if (!in_array($tipoExtra, $tiposPcPermitidos, true)) $tipoExtra = 'computador';
                $pcExtrasLimpios[] = [
                    'id' => mb_substr($idExtra, 0, 40, 'UTF-8'),
                    'nombre' => $nombreExtra,
                    'cargo' => mb_substr(trim((string)($pcExtraCargosPost[$i] ?? '')), 0, 120, 'UTF-8'),
                    'tipo' => $tipoExtra,
                    'revision' => $revisionExtra,
                ];
            }
        }

        $data = infraAdminLeer($pdo, $sucursalPost);
        $data['pc_revision'] = $revisionesLimpias;
        $data['pc_excluidos'] = array_keys($pcExcluidosLimpios);
        $data['pc_extras'] = $pcExtrasLimpios;

        /* Equipos sacados del listado: dejan de contar como PC de la sucursal. */
        $equiposFueraLimpios = [];
        $equiposFueraPost = $_POST['equipo_excluir'] ?? [];
        if (is_array($equiposFueraPost)) {
            foreach (array_slice($equiposFueraPost, 0, 500) as $idFuera) {
                $idFuera = (int)$idFuera;
                if ($idFuera > 0) $equiposFueraLimpios[(string)$idFuera] = true;
            }
        }
        $data['equipos_excluidos'] = array_keys($equiposFueraLimpios);

        /* Inventario: los equipos que se marcaron como presentes en la visita. */
        $presentesLimpios = [];
        $presentesPost = $_POST['equipo_presente'] ?? [];
        if (is_array($presentesPost)) {
            foreach (array_slice($presentesPost, 0, 500) as $idPresente) {
                $idPresente = (int)$idPresente;
                if ($idPresente > 0) $presentesLimpios[(string)$idPresente] = true;
            }
        }
        $data['equipos_presentes'] = array_keys($presentesLimpios);
        unset($data['pc_override']);
        $camposInformePc = ['pc_problemas', 'pc_perifericos', 'pc_requerimiento'];
        $informe = isset($data['informe_tecnico']) && is_array($data['informe_tecnico'])
            ? $data['informe_tecnico']
            : [];
        foreach ($camposInformePc as $campoInformePc) {
            if (!array_key_exists($campoInformePc, $_POST)) continue;
            $informe[$campoInformePc] = mb_substr(
                trim((string)$_POST[$campoInformePc]),
                0,
                4000,
                'UTF-8'
            );
        }
        if ($informe) {
            $data['informe_tecnico'] = $informe;
        }
        $data['pc_total_notebook'] = max(0, (int)($_POST['pc_total_notebook'] ?? 0));
        $data['pc_total_computador'] = max(0, (int)($_POST['pc_total_computador'] ?? 0));
        $data['pc_renovar_notebook'] = max(0, (int)($_POST['pc_renovar_notebook'] ?? 0));
        $data['pc_renovar_computador'] = max(0, (int)($_POST['pc_renovar_computador'] ?? 0));
        $stmt = $pdo->prepare("
            INSERT INTO sucursales_infra_admin (sucursal, data_json)
            VALUES (?, ?)
            ON DUPLICATE KEY UPDATE data_json = VALUES(data_json)
        ");
        $stmt->execute([$sucursalPost, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }

    header('Location: sucursales_infra.php?sucursal=' . rawurlencode($sucursalPost));
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'save_infra_admin') {
    if (function_exists('bloquearSiNoAdmin')) bloquearSiNoAdmin();

    $sucursalPost = trim((string)($_POST['sucursal'] ?? ''));
    $sectionPost = trim((string)($_POST['section'] ?? ''));
    if ($sucursalPost !== '' && isset($camposInfraAdmin[$sectionPost])) {
        $data = infraAdminLeer($pdo, $sucursalPost);
        foreach ($camposInfraAdmin[$sectionPost] as $campo) {
            if (!array_key_exists($campo, $_POST)) continue;
            $data[$campo] = trim((string)($_POST[$campo] ?? ''));
        }

        /* Los listados se guardan antes de copiar al informe: hay números del
           informe que se cuentan desde ellos. */
        if (isset($coleccionesInfraAdmin[$sectionPost])) {
            $especificacion = $coleccionesInfraAdmin[$sectionPost];
            $listas = isset($especificacion['key']) ? [$especificacion] : $especificacion;
            foreach ($listas as $coleccion) {
                $filasPost = $_POST[$coleccion['key']] ?? [];
                $filasLimpias = [];

                /* Columnas que el usuario agregó a mano: se guardan sus nombres
                   y pasan a ser campos más de cada fila. */
                $columnasPropias = [];
                if (!empty($coleccion['columnasKey'])) {
                    $columnasPost = $_POST[$coleccion['columnasKey']] ?? [];
                    if (is_array($columnasPost)) {
                        foreach (array_slice($columnasPost, 0, 8, true) as $idColumna => $nombreColumna) {
                            $idColumna = preg_replace('/[^a-z0-9_]+/', '', strtolower((string)$idColumna));
                            $nombreColumna = mb_substr(trim((string)$nombreColumna), 0, 40, 'UTF-8');
                            if ($idColumna === '' || $nombreColumna === '') continue;
                            $columnasPropias[$idColumna] = $nombreColumna;
                        }
                    }
                    $data[$coleccion['columnasKey']] = $columnasPropias;
                }
                $camposColeccion = array_merge($coleccion['fields'], array_keys($columnasPropias));

                if (is_array($filasPost)) {
                    foreach (array_slice($filasPost, 0, 60) as $filaPost) {
                        if (!is_array($filaPost)) continue;
                        $fila = [];
                        $tieneDatos = false;
                        /* La fila existe solo si tiene datos propios: un estado
                           elegido por descuido no debe crear un registro vacío. */
                        $camposClave = array_merge($coleccion['requiere'] ?? $coleccion['fields'], array_keys($columnasPropias));
                        foreach ($camposColeccion as $campo) {
                            $valor = trim((string)($filaPost[$campo] ?? ''));
                            // Los montos se guardan sin $ ni puntos.
                            if ((($coleccion['formatos'] ?? [])[$campo] ?? '') === 'money') {
                                $valor = preg_replace('/\D+/', '', $valor);
                            }
                            $fila[$campo] = $valor;
                            if ($valor !== '' && in_array($campo, $camposClave, true)) $tieneDatos = true;
                        }
                        /* "Otro" se reemplaza por el nombre que se escribió. */
                        foreach ($coleccion['combinar'] ?? [] as $campoBase => $campoLibre) {
                            $libre = trim((string)($fila[$campoLibre] ?? ''));
                            if ($libre !== '' && strcasecmp(trim((string)($fila[$campoBase] ?? '')), 'Otro') === 0) {
                                $fila[$campoBase] = $libre;
                            }
                            unset($fila[$campoLibre]);
                        }
                        if ($tieneDatos) $filasLimpias[] = $fila;
                    }
                }

                $data[$coleccion['key']] = $filasLimpias;
            }
        }

        /* Las cámaras de la tarjeta son las del maestro: lo que se escribe acá se
           guarda en camaras_seguridad. Las filas nuevas se crean con esta
           sucursal y las que se sacaron con el basurero se borran. */
        if ($sectionPost === 'camaras') {
            $filasCam = is_array($_POST['camaras_items'] ?? null) ? $_POST['camaras_items'] : [];
            foreach (array_slice($filasCam, 0, 80) as $filaCam) {
                if (!is_array($filaCam)) continue;
                $idCam = trim((string)($filaCam['cam_id'] ?? ''));
                $campos = [
                    'ubicacion' => mb_substr(trim((string)($filaCam['ubicacion'] ?? '')), 0, 180, 'UTF-8'),
                    'marca_modelo' => mb_substr(trim((string)($filaCam['marca_modelo'] ?? '')), 0, 160, 'UTF-8'),
                    'tipo_equipo' => mb_substr(trim((string)($filaCam['tipo_equipo'] ?? '')), 0, 80, 'UTF-8'),
                    'estado' => mb_substr(trim((string)($filaCam['estado'] ?? '')), 0, 30, 'UTF-8'),
                    'ip_url' => mb_substr(trim((string)($filaCam['ip'] ?? '')), 0, 255, 'UTF-8'),
                ];
                $claveNueva = trim((string)($filaCam['cam_clave'] ?? ''));

                if ($idCam !== '' && ctype_digit($idCam)) {
                    $stCam = $pdo->prepare("SELECT clave_enc FROM camaras_seguridad WHERE id = ? LIMIT 1");
                    $stCam->execute([$idCam]);
                    $claveEncActual = $stCam->fetch(PDO::FETCH_COLUMN);
                    if ($claveEncActual === false) continue;   // la cámara ya no existe
                    $claveVieja = descifrarClaveCamara((string)$claveEncActual);

                    $sets = [];
                    $valores = [];
                    foreach ($campos as $campo => $valor) {
                        $sets[] = "$campo = ?";
                        $valores[] = $valor !== '' ? $valor : null;
                    }
                    /* La clave solo se reescribe si de verdad cambió. */
                    if ($claveNueva !== $claveVieja) {
                        $sets[] = 'clave_enc = ?';
                        $valores[] = $claveNueva !== '' ? cifrarClaveCamara($claveNueva) : null;
                    }
                    $valores[] = (int)$idCam;
                    $pdo->prepare("UPDATE camaras_seguridad SET " . implode(', ', $sets) . " WHERE id = ?")->execute($valores);
                } else {
                    /* Fila nueva: se crea en el maestro con esta sucursal. */
                    if (implode('', $campos) === '' && $claveNueva === '') continue;
                    $nombreCam = $campos['ubicacion'] !== '' ? $campos['ubicacion'] : ($campos['marca_modelo'] !== '' ? $campos['marca_modelo'] : 'Cámara');
                    $pdo->prepare("
                        INSERT INTO camaras_seguridad (nombre, sucursal, ubicacion, marca_modelo, tipo_equipo, estado, ip_url, clave_enc)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ")->execute([
                        mb_substr($nombreCam, 0, 160, 'UTF-8'),
                        $sucursalPost,
                        $campos['ubicacion'] !== '' ? $campos['ubicacion'] : null,
                        $campos['marca_modelo'] !== '' ? $campos['marca_modelo'] : null,
                        $campos['tipo_equipo'] !== '' ? $campos['tipo_equipo'] : null,
                        $campos['estado'] !== '' ? $campos['estado'] : 'Activa',
                        $campos['ip_url'] !== '' ? $campos['ip_url'] : null,
                        $claveNueva !== '' ? cifrarClaveCamara($claveNueva) : null,
                    ]);
                }
            }

            /* Lo que se sacó de la planilla se borra del maestro. Nunca se borra
               una cámara que vino en las filas: si está a la vista, no se sacó. */
            $borrarCam = array_values(array_filter(array_map('intval', explode(',', (string)($_POST['camaras_eliminar'] ?? '')))));
            $presentesCam = [];
            foreach ($filasCam as $filaChk) {
                if (is_array($filaChk) && (int)($filaChk['cam_id'] ?? 0) > 0) $presentesCam[] = (int)$filaChk['cam_id'];
            }
            $borrarCam = array_values(array_diff($borrarCam, $presentesCam));
            if ($borrarCam) {
                /* Van a la papelera, recuperables por 30 días. */
                require_once 'papelera_lib.php';
                foreach ($borrarCam as $idCamB) {
                    $stCamB = $pdo->prepare("SELECT nombre, sucursal FROM camaras_seguridad WHERE id = ? LIMIT 1");
                    $stCamB->execute([$idCamB]);
                    $datosCamB = $stCamB->fetch(PDO::FETCH_ASSOC) ?: [];
                    enviarAPapelera($pdo, 'camaras', 'camaras_seguridad', (int)$idCamB,
                        (string)($datosCamB['nombre'] ?? 'Cámara'), (string)($datosCamB['sucursal'] ?? $sucursalPost));
                }
            }
        }

        /* Los puntos no operativos que van al informe son los "malos" del listado. */
        if ($sectionPost === 'red') {
            $data['puntos_red_no_operativos'] = (string)sumaMalosInfra($data['puntos_red_items'] ?? []);
            $data['puntos_electricos_no_operativos'] = (string)sumaMalosInfra($data['puntos_electricos_items'] ?? []);
        }

        if (isset($camposInformePorSeccion[$sectionPost])) {
            $informe = isset($data['informe_tecnico']) && is_array($data['informe_tecnico'])
                ? $data['informe_tecnico']
                : [];
            foreach ($camposInformePorSeccion[$sectionPost] as $campoInforme) {
                $informe[$campoInforme] = mb_substr(
                    trim((string)($data[$campoInforme] ?? '')),
                    0,
                    4000,
                    'UTF-8'
                );
            }
            $data['informe_tecnico'] = $informe;
        }

        $stmt = $pdo->prepare("
            INSERT INTO sucursales_infra_admin (sucursal, data_json)
            VALUES (?, ?)
            ON DUPLICATE KEY UPDATE data_json = VALUES(data_json)
        ");
        $stmt->execute([$sucursalPost, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }

    header('Location: sucursales_infra.php?sucursal=' . rawurlencode($sucursalPost));
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'save_sucursal_informe') {
    if (function_exists('bloquearSiNoAdmin')) bloquearSiNoAdmin();

    $sucursalPost = trim((string)($_POST['sucursal'] ?? ''));
    if ($sucursalPost !== '') {
        $data = infraAdminLeer($pdo, $sucursalPost);
        $informe = isset($data['informe_tecnico']) && is_array($data['informe_tecnico'])
            ? $data['informe_tecnico']
            : [];
        foreach ($camposInformeSucursal as $campo) {
            if (!array_key_exists($campo, $_POST)) continue;
            $valor = trim((string)$_POST[$campo]);
            $informe[$campo] = mb_substr($valor, 0, 4000, 'UTF-8');
        }
        $data['informe_tecnico'] = $informe;

        $stmt = $pdo->prepare("
            INSERT INTO sucursales_infra_admin (sucursal, data_json)
            VALUES (?, ?)
            ON DUPLICATE KEY UPDATE data_json = VALUES(data_json)
        ");
        $stmt->execute([$sucursalPost, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }

    header('Location: sucursales_infra.php?sucursal=' . rawurlencode($sucursalPost) . '&informe_guardado=1');
    exit;
}

$sucursalesBase = cargarTodo($pdo, "SELECT id, zona, nombre, orden FROM sucursales ORDER BY orden ASC, nombre ASC");
$usuarios = cargarTodo($pdo, "
    SELECT rut, nombre, cargo, sucursal, bloqueado, nombre_equipo, mac_asig
    FROM usuarios
    WHERE bloqueado IS NULL
       OR TRIM(bloqueado) = ''
       OR LOWER(TRIM(bloqueado)) IN ('no', '0', 'activo')
    ORDER BY nombre ASC
");
$equipos = cargarTodo($pdo, "SELECT id, mac, nombre_equipo, usuario_asignado, sucursal_usuario, area_usuario, estado_equipo, inactivo, marca_modelo, tipo_equipo, numero_serie, conexion_remota FROM equipos ORDER BY nombre_equipo ASC");
/* Fuera del inventario: los dados de baja por nombre y los que en el maestro
   quedaron marcados como no funcionando. */
$equipos = array_values(array_filter(
    $equipos,
    fn($eq) => !equipoFueraDeInventarioInfra($eq['nombre_equipo'] ?? '') && !equipoInactivoInfra($eq['inactivo'] ?? '')
));
/* Usuarios bloqueados: si tienen un equipo asignado, ese equipo quedó liberado. */
$usuariosBloqueados = cargarTodo($pdo, "
    SELECT rut, nombre, sucursal, nombre_equipo
    FROM usuarios
    WHERE LOWER(TRIM(COALESCE(bloqueado, ''))) IN ('si', 's', '1', 'bloqueado')
");
$bloqueadosPorNombreInfra = [];
$bloqueadosPorEquipoInfra = [];
foreach ($usuariosBloqueados as $bloq) {
    $keyNombreBloq = normalizarSucursalInfra($bloq['nombre'] ?? '');
    if ($keyNombreBloq !== '') $bloqueadosPorNombreInfra[$keyNombreBloq] = $bloq;
    $keyEquipoBloq = normalizarSucursalInfra($bloq['nombre_equipo'] ?? '');
    if ($keyEquipoBloq !== '') $bloqueadosPorEquipoInfra[$keyEquipoBloq] = $bloq;
}
$impresoras = cargarTodo($pdo, "SELECT id, sucursal, ubicacion_fisica, modelo, hh, tipo_uso, ip, numero_serie, estado, mal_estado, fecha_compra, ultimo_contador, vida_util_copias FROM impresoras ORDER BY sucursal ASC, ubicacion_fisica ASC, hh ASC");
$remotos = cargarTodo($pdo, "SELECT id, usuario, servidor, asignado_1, asignado_2, asignado_3 FROM remotos ORDER BY usuario ASC");
$camaras = cargarTodo($pdo, "SELECT id, nombre, sucursal, ubicacion, ip_url, marca_modelo, tipo_equipo, estado, usuario_acceso, clave_enc FROM camaras_seguridad ORDER BY nombre ASC");
$chips = cargarTodo($pdo, "SELECT id, pcs, sim, encargado, notas FROM chips_moviles ORDER BY encargado ASC");
$enlaces = cargarTodo($pdo, "SELECT * FROM redes_enlaces ORDER BY sucursal ASC, configuracion ASC");
$redesEquipos = cargarTodo($pdo, "SELECT * FROM redes_equipos ORDER BY sucursal ASC, nivel ASC, tipo_equipo ASC");

$sucursalesMap = [];
foreach ($sucursalesBase as $s) {
    $nombre = trim((string)($s['nombre'] ?? ''));
    if ($nombre === '') continue;
    $sucursalesMap[normalizarSucursalInfra($nombre)] = [
        'nombre' => $nombre,
        'zona' => trim((string)($s['zona'] ?? '')),
        'orden' => (int)($s['orden'] ?? 9999)
    ];
}

foreach ([$usuarios, $equipos, $impresoras, $remotos, $camaras, $enlaces, $redesEquipos] as $dataset) {
    foreach ($dataset as $row) {
        $posibles = [
            $row['sucursal'] ?? '',
            $row['sucursal_usuario'] ?? '',
            $row['asignado_2'] ?? ''
        ];
        foreach ($posibles as $nombre) {
            $nombre = trim((string)$nombre);
            if ($nombre === '') continue;
            $key = normalizarSucursalInfra($nombre);
            if ($key !== '' && !isset($sucursalesMap[$key])) {
                $sucursalesMap[$key] = ['nombre' => $nombre, 'zona' => 'Sin zona', 'orden' => 9999];
            }
        }
    }
}

uasort($sucursalesMap, function($a, $b) {
    $orden = ($a['orden'] ?? 9999) <=> ($b['orden'] ?? 9999);
    return $orden !== 0 ? $orden : strcasecmp($a['nombre'] ?? '', $b['nombre'] ?? '');
});

$sucursalesBusqueda = array_values($sucursalesMap);
$sucursalSolicitada = trim((string)($_GET['sucursal'] ?? ''));
$sucursalKey = normalizarSucursalInfra($sucursalSolicitada);
$sucursalActual = $sucursalKey !== '' && isset($sucursalesMap[$sucursalKey]) ? $sucursalesMap[$sucursalKey] : null;
$nombreSucursal = $sucursalActual['nombre'] ?? '';
$zonaSucursal = $sucursalActual['zona'] ?? '';
$infraAdmin = $nombreSucursal !== '' ? infraAdminLeer($pdo, $nombreSucursal) : [];
$puedeEditarInfra = function_exists('esAdmin') ? esAdmin() : false;
$informeTecnico = isset($infraAdmin['informe_tecnico']) && is_array($infraAdmin['informe_tecnico'])
    ? $infraAdmin['informe_tecnico']
    : [];
$informeTecnico['fecha_visita'] = trim((string)($informeTecnico['fecha_visita'] ?? '')) ?: date('Y-m-d');
$informeTecnico['preparado_por'] = trim((string)($informeTecnico['preparado_por'] ?? '')) ?: 'Informática Treck';
foreach ($camposInformeSucursal as $campoInforme) {
    if (!array_key_exists($campoInforme, $informeTecnico)) $informeTecnico[$campoInforme] = '';
}

function coincideSucursalInfra($valor, $key) {
    return $key !== '' && normalizarSucursalInfra($valor) === $key;
}

function textoContieneSucursalInfra($valor, $key) {
    return $key !== '' && strpos(normalizarSucursalInfra($valor), $key) !== false;
}

/* La fila del maestro de cámaras que guarda el acceso a la cuenta (Ezviz), no
   una cámara: se reconoce por la marca y se muestra aparte. */
function esCuentaCamaraInfra($camara) {
    return strpos(normalizarSucursalInfra($camara['marca_modelo'] ?? ''), 'inicio de sesion') !== false;
}

/* El maestro de cámaras no trae la sucursal cargada, así que se reconoce por el
   nombre: "Antof 03" es Antofagasta y "Viña 01" es Viña del Mar. Se compara en
   los dos sentidos, porque unos nombres traen la sucursal completa y otros
   abreviada. */
function camaraEsDeSucursalInfra($camara, $sucursalKey) {
    if ($sucursalKey === '' || esCuentaCamaraInfra($camara)) return false;
    if (coincideSucursalInfra($camara['sucursal'] ?? '', $sucursalKey)) return true;
    $nombre = normalizarSucursalInfra($camara['nombre'] ?? '');
    if ($nombre === '') return false;
    if (strpos($nombre, $sucursalKey) !== false) return true;
    // "antof 03" queda en "antof", "temuco01" en "temuco".
    $token = trim(preg_replace('/\s+/', ' ', preg_replace('/\d+/', ' ', $nombre)));
    if ($token === '' || mb_strlen($token, 'UTF-8') < 4) return false;
    return strpos($sucursalKey, $token) === 0;
}

/* Lo que se muestra en la columna Clave, ya sea en el listado o en la planilla. */
function claveTextoCamaraInfra(array $cred, $puedeVer) {
    if (empty($cred['tiene_clave'])) return 'Sin clave';
    if (!$puedeVer) return 'Bloqueada';
    return ($cred['clave'] ?? '') !== '' ? $cred['clave'] : 'No se pudo leer';
}

$usuariosSucursal = $equiposSucursal = $impresorasSucursal = $remotosSucursal = $camarasSucursal = $chipsSucursal = $enlacesSucursal = $redesSucursal = [];
$pcBuenos = $pcReparacion = $pcCambio = 0;

if ($sucursalActual) {
    foreach ($usuarios as $u) {
        if (coincideSucursalInfra($u['sucursal'] ?? '', $sucursalKey)) {
            $usuariosSucursal[] = $u;
        }
    }

    foreach ($equipos as $eq) {
        if (coincideSucursalInfra($eq['sucursal_usuario'] ?? '', $sucursalKey)) {
            $equiposSucursal[] = $eq;
            $cat = estadoEquipoCategoria($eq['estado_equipo'] ?? '', $eq['inactivo'] ?? 0);
            if ($cat === 'reparacion') $pcReparacion++;
            elseif ($cat === 'cambio') $pcCambio++;
            else $pcBuenos++;
        }
    }

    /* Hay equipos con la sucursal en blanco que igual son de acá: se reconocen
       por el prefijo del nombre (10-XXX es Puerto Montt) o por el servidor de
       la conexión remota. Se suman al inventario marcados como inferidos. */
    $prefijosSucursalInfra = [];
    $remotosSucursalInfra = [];
    foreach ($equipos as $eq) {
        $sucEq = trim((string)($eq['sucursal_usuario'] ?? ''));
        if ($sucEq === '') continue;
        $prefEq = prefijoEquipoInfra($eq['nombre_equipo'] ?? '');
        if ($prefEq !== '') {
            $prefijosSucursalInfra[$prefEq][normalizarSucursalInfra($sucEq)] =
                ($prefijosSucursalInfra[$prefEq][normalizarSucursalInfra($sucEq)] ?? 0) + 1;
        }
        if (coincideSucursalInfra($sucEq, $sucursalKey)) {
            $remoto = strtoupper(trim((string)($eq['conexion_remota'] ?? '')));
            if ($remoto === '') continue;
            $token = preg_replace('/\d+$/', '', trim(substr($remoto, strrpos($remoto, '/') === false ? 0 : strrpos($remoto, '/') + 1)));
            if (strlen($token) >= 5) $remotosSucursalInfra[$token] = true;
        }
    }
    /* Códigos PC oficiales: el nombre del equipo es "código - área - iniciales -
       tipo" (ej: 13-INF-IH-NB). Esta es la tabla del sistema; si aparece un
       código que no está acá, se cae al conteo de los que sí tienen sucursal. */
    $prefijosOficialesInfra = [
        '2'  => 'Antofagasta',
        '3'  => 'Copiapo',
        '4'  => 'La Serena',
        '5'  => 'Viña del mar',
        '6'  => 'Rancagua',
        '7'  => 'Talca',
        '8'  => 'Concepcion',
        '9'  => 'Temuco',
        '10' => 'Puerto Montt',
        '11' => 'Arica',
        '12' => 'Punta Arenas',
        '13' => 'Casa Matriz',
        '14' => 'Sala de Ventas',
        '15' => 'Los Andes',
        '16' => 'Iquique',
        '17' => 'Quilicura',
        '18' => 'Los Angeles',
        '20' => 'Valle Grande',
        '21' => 'Calama',
        '41' => 'Salamanca',
        'UY' => 'Uruguay',
        'PE' => 'Peru',
    ];
    $prefijosPropiosInfra = [];
    foreach ($prefijosOficialesInfra as $prefijo => $sucursalPrefijo) {
        if (coincideSucursalInfra($sucursalPrefijo, $sucursalKey)) $prefijosPropiosInfra[$prefijo] = true;
    }
    /* Solo para códigos que no estén en la tabla: se usa el más frecuente. */
    foreach ($prefijosSucursalInfra as $prefijo => $conteos) {
        if (isset($prefijosOficialesInfra[(string)$prefijo])) continue;
        $total = array_sum($conteos);
        $propio = $conteos[$sucursalKey] ?? 0;
        if ($total > 0 && $propio > 0 && ($propio / $total) >= 0.7) $prefijosPropiosInfra[(string)$prefijo] = true;
    }
    foreach ($equipos as $eq) {
        if (trim((string)($eq['sucursal_usuario'] ?? '')) !== '') continue;
        $porQue = '';
        /* Si su usuario (aunque esté bloqueado) es de esta sucursal, es de acá. */
        $keyUsuarioEq = normalizarSucursalInfra($eq['usuario_asignado'] ?? '');
        if ($keyUsuarioEq !== '' && isset($bloqueadosPorNombreInfra[$keyUsuarioEq])
            && coincideSucursalInfra($bloqueadosPorNombreInfra[$keyUsuarioEq]['sucursal'] ?? '', $sucursalKey)) {
            $porQue = 'usuario asignado (' . trim((string)$eq['usuario_asignado']) . ')';
        }
        $keyNombreEq = normalizarSucursalInfra($eq['nombre_equipo'] ?? '');
        if ($porQue === '' && $keyNombreEq !== '' && isset($bloqueadosPorEquipoInfra[$keyNombreEq])
            && coincideSucursalInfra($bloqueadosPorEquipoInfra[$keyNombreEq]['sucursal'] ?? '', $sucursalKey)) {
            $porQue = 'equipo registrado a ' . trim((string)($bloqueadosPorEquipoInfra[$keyNombreEq]['nombre'] ?? ''));
        }
        if ($porQue === '') {
            $prefOrfano = prefijoEquipoInfra($eq['nombre_equipo'] ?? '');
            if ($prefOrfano !== '' && isset($prefijosPropiosInfra[$prefOrfano])) {
                $porQue = 'código ' . $prefOrfano . ' del nombre';
            }
        }
        if ($porQue === '' && $remotosSucursalInfra) {
            $remoto = strtoupper(trim((string)($eq['conexion_remota'] ?? '')));
            foreach (array_keys($remotosSucursalInfra) as $token) {
                if ($remoto !== '' && strpos($remoto, $token) !== false) {
                    $porQue = 'conexión remota ' . $token;
                    break;
                }
            }
        }
        if ($porQue === '') continue;
        $eq['_sucursal_inferida'] = $porQue;
        $equiposSucursal[] = $eq;
    }

    foreach ($impresoras as $imp) {
        if (coincideSucursalInfra($imp['sucursal'] ?? '', $sucursalKey)) $impresorasSucursal[] = $imp;
    }

    foreach ($remotos as $r) {
        if (coincideSucursalInfra($r['asignado_2'] ?? '', $sucursalKey)) $remotosSucursal[] = $r;
    }

    foreach ($camaras as $cam) {
        if (camaraEsDeSucursalInfra($cam, $sucursalKey)) $camarasSucursal[] = $cam;
    }

    foreach ($chips as $chip) {
        if (textoContieneSucursalInfra(($chip['encargado'] ?? '') . ' ' . ($chip['notas'] ?? ''), $sucursalKey)) {
            $chipsSucursal[] = $chip;
        }
    }

    foreach ($enlaces as $enl) {
        if (coincideSucursalInfra($enl['sucursal'] ?? '', $sucursalKey)) $enlacesSucursal[] = $enl;
    }

    foreach ($redesEquipos as $red) {
        if (coincideSucursalInfra($red['sucursal'] ?? '', $sucursalKey)) $redesSucursal[] = $red;
    }
}

$equiposAsignadosPorUsuarioInfra = [];
$equiposPorNombreInfra = [];
foreach ($equiposSucursal as $equipoInfra) {
    $usuarioKeyInfra = normalizarSucursalInfra($equipoInfra['usuario_asignado'] ?? '');
    $equipoKeyInfra = normalizarSucursalInfra($equipoInfra['nombre_equipo'] ?? '');
    if ($usuarioKeyInfra !== '') $equiposAsignadosPorUsuarioInfra[$usuarioKeyInfra] = $equipoInfra;
    if ($equipoKeyInfra !== '') $equiposPorNombreInfra[$equipoKeyInfra] = $equipoInfra;
}

$usuariosPcSucursal = $usuariosSucursal;
$pcRevisionGuardadaInfra = isset($infraAdmin['pc_revision']) && is_array($infraAdmin['pc_revision'])
    ? $infraAdmin['pc_revision']
    : [];
$pcExcluidosInfra = isset($infraAdmin['pc_excluidos']) && is_array($infraAdmin['pc_excluidos'])
    ? array_fill_keys(array_map('strval', $infraAdmin['pc_excluidos']), true)
    : [];
$pcExtrasInfra = isset($infraAdmin['pc_extras']) && is_array($infraAdmin['pc_extras'])
    ? array_values(array_filter($infraAdmin['pc_extras'], 'is_array'))
    : [];
$pcRevisionPermitidaInfra = ['sin_revisar', 'sin_cambio', 'mantencion', 'cambio'];
$pcRevisionLabelsInfra = [
    'sin_revisar' => 'Sin revisar',
    'sin_cambio' => 'Sin cambio',
    'mantencion' => 'Mantenci&oacute;n',
    'cambio' => 'Cambio',
];
foreach ($usuariosPcSucursal as &$usuarioPcInfra) {
    $rutInfra = trim((string)($usuarioPcInfra['rut'] ?? ''));
    if ($rutInfra !== '' && isset($pcExcluidosInfra[$rutInfra])) {
        $usuarioPcInfra['_pc_excluido'] = true;
        continue;
    }
    $usuarioKeyInfra = normalizarSucursalInfra($usuarioPcInfra['nombre'] ?? '');
    $equipoKeyInfra = normalizarSucursalInfra($usuarioPcInfra['nombre_equipo'] ?? '');
    $macInfra = trim((string)($usuarioPcInfra['mac_asig'] ?? ''));
    $equipoDetectadoInfra = $equiposPorNombreInfra[$equipoKeyInfra]
        ?? $equiposAsignadosPorUsuarioInfra[$usuarioKeyInfra]
        ?? null;
    $pcSistemaInfra =
        is_array($equipoDetectadoInfra)
        || valorInfraUtil($usuarioPcInfra['nombre_equipo'] ?? '')
        || valorInfraUtil($macInfra);
    $usuarioPcInfra['_pc_asignado_sistema'] = $pcSistemaInfra;
    $usuarioPcInfra['_pc_asignado'] = $pcSistemaInfra;
    $usuarioPcInfra['_pc_tipo_sistema'] = is_array($equipoDetectadoInfra)
        ? clasificarEquipoInfra($equipoDetectadoInfra)
        : (preg_match('/(^| )nb( |$)/', normalizarSucursalInfra($usuarioPcInfra['nombre_equipo'] ?? '')) ? 'notebook' : 'computador');
    $revisionInfra = trim((string)($pcRevisionGuardadaInfra[$rutInfra] ?? 'sin_revisar'));
    $usuarioPcInfra['_pc_revision'] = in_array($revisionInfra, $pcRevisionPermitidaInfra, true)
        ? $revisionInfra
        : 'sin_revisar';
}
unset($usuarioPcInfra);
/* Los usuarios sacados del listado con la X no se pierden: se guardan aparte
   para poder mostrarlos y restaurarlos desde la misma tarjeta. */
$usuariosPcOcultosInfra = array_values(array_filter($usuariosPcSucursal, function($usuarioInfra) {
    return !empty($usuarioInfra['_pc_excluido']) && trim((string)($usuarioInfra['rut'] ?? '')) !== '';
}));
$usuariosPcSucursal = array_values(array_filter($usuariosPcSucursal, function($usuarioInfra) {
    return empty($usuarioInfra['_pc_excluido']);
}));
foreach ($pcExtrasInfra as $idxExtraInfra => $extraInfra) {
    $nombreExtraInfra = trim((string)($extraInfra['nombre'] ?? ''));
    if ($nombreExtraInfra === '') continue;
    $idExtraInfra = preg_replace('/[^a-zA-Z0-9_-]+/', '', (string)($extraInfra['id'] ?? ''));
    if ($idExtraInfra === '') $idExtraInfra = 'extra_' . $idxExtraInfra;
    $revisionExtraInfra = trim((string)($extraInfra['revision'] ?? 'sin_revisar'));
    if (!in_array($revisionExtraInfra, $pcRevisionPermitidaInfra, true)) $revisionExtraInfra = 'sin_revisar';
    $tipoExtraInfra = trim((string)($extraInfra['tipo'] ?? 'computador'));
    if (!in_array($tipoExtraInfra, ['computador', 'notebook'], true)) $tipoExtraInfra = 'computador';
    $usuariosPcSucursal[] = [
        'rut' => 'extra:' . $idExtraInfra,
        'nombre' => $nombreExtraInfra,
        'cargo' => trim((string)($extraInfra['cargo'] ?? '')),
        'sucursal' => $nombreSucursal,
        '_pc_manual' => true,
        '_pc_extra_id' => $idExtraInfra,
        '_pc_asignado_sistema' => true,
        '_pc_asignado' => true,
        '_pc_tipo_sistema' => $tipoExtraInfra,
        '_pc_revision' => $revisionExtraInfra,
    ];
}
/* --- Inventario de equipos de la sucursal ---
   Una fila por equipo (tenga o no usuario) y al final los usuarios activos que
   no tienen equipo asignado. Lo que no se marque como presente queda avisado. */
$equiposPresentesInfra = (isset($infraAdmin['equipos_presentes']) && is_array($infraAdmin['equipos_presentes']))
    ? array_fill_keys(array_map('strval', $infraAdmin['equipos_presentes']), true)
    : [];
/* Equipos que se sacaron del listado con la X: dejan de contar. */
$equiposExcluidosInfra = (isset($infraAdmin['equipos_excluidos']) && is_array($infraAdmin['equipos_excluidos']))
    ? array_fill_keys(array_map('strval', $infraAdmin['equipos_excluidos']), true)
    : [];
$equiposFueraInfra = [];
$inventarioPcInfra = [];
$usuariosConEquipoInfra = [];
foreach ($equiposSucursal as $equipoInv) {
    if (isset($equiposExcluidosInfra[(string)($equipoInv['id'] ?? '')])) { $equiposFueraInfra[] = $equipoInv; continue; }
    $usuarioDelEquipo = null;
    $keyUsuarioEquipo = normalizarSucursalInfra($equipoInv['usuario_asignado'] ?? '');
    $keyNombreEquipo = normalizarSucursalInfra($equipoInv['nombre_equipo'] ?? '');
    foreach ($usuariosPcSucursal as $usuarioInv) {
        if (!empty($usuarioInv['_pc_manual'])) continue;
        $rutInv = trim((string)($usuarioInv['rut'] ?? ''));
        if ($rutInv === '' || isset($usuariosConEquipoInfra[$rutInv])) continue;
        $calzaPorNombre = $keyUsuarioEquipo !== '' && normalizarSucursalInfra($usuarioInv['nombre'] ?? '') === $keyUsuarioEquipo;
        $calzaPorEquipo = $keyNombreEquipo !== '' && normalizarSucursalInfra($usuarioInv['nombre_equipo'] ?? '') === $keyNombreEquipo;
        if ($calzaPorNombre || $calzaPorEquipo) {
            $usuarioDelEquipo = $usuarioInv;
            $usuariosConEquipoInfra[$rutInv] = true;
            break;
        }
    }
    $inventarioPcInfra[] = ['equipo' => $equipoInv, 'usuario' => $usuarioDelEquipo];
}
/* Esta tarjeta es de PC: solo se listan equipos. Los usuarios se ven en su
   propio listado (botón "Ver" de la tarjeta de datos de la sucursal).
   Primero los que tienen usuario y después los que están solos (sin usuario o
   liberados porque su usuario quedó bloqueado). */
$conUsuarioInfra = [];
$solosInfra = [];
foreach ($inventarioPcInfra as $filaOrden) {
    if (pcOcupadoInfra($filaOrden, $bloqueadosPorNombreInfra)) $conUsuarioInfra[] = $filaOrden;
    else $solosInfra[] = $filaOrden;
}
$primerSoloInfra = count($conUsuarioInfra);
$inventarioPcInfra = array_merge($conUsuarioInfra, $solosInfra);
/* Cuentas de PC de la sucursal: cuántos hay, cuántos están en uso y cuántos
   están sobrando (sin usuario asignado). */
$pcTotalInventarioInfra = 0;
$pcEnUsoInfra = 0;
foreach ($inventarioPcInfra as $filaInv) {
    if (!$filaInv['equipo']) continue;
    $pcTotalInventarioInfra++;
    if (pcOcupadoInfra($filaInv, $bloqueadosPorNombreInfra)) $pcEnUsoInfra++;
}
$pcSobrandoInfra = $pcTotalInventarioInfra - $pcEnUsoInfra;

/* Mientras no se haya marcado nada, no hay inventario hecho: no se avisa nada
   en rojo, porque no es que falten equipos, es que no se han revisado. */
$inventarioHechoInfra = !empty($equiposPresentesInfra);
$equiposNoEncontradosInfra = 0;
if ($inventarioHechoInfra) {
    foreach ($inventarioPcInfra as $filaInv) {
        if (!$filaInv['equipo']) continue;
        if (!isset($equiposPresentesInfra[(string)($filaInv['equipo']['id'] ?? '')])) $equiposNoEncontradosInfra++;
    }
}

$usuariosConPcInfra = count(array_filter($usuariosPcSucursal, function($usuarioInfra) {
    return !empty($usuarioInfra['_pc_asignado']);
}));
$usuariosSinPcInfra = count($usuariosPcSucursal) - $usuariosConPcInfra;
$usuariosParaCambioInfra = count(array_filter($usuariosPcSucursal, function($usuarioInfra) {
    return ($usuarioInfra['_pc_revision'] ?? '') === 'cambio';
}));
/* Los totales del informe salen del inventario de equipos de la sucursal: es lo
   que la sección 1 del PDF llama "Inventario y Estado de Equipos". */
$pcTotalNotebookInfra = 0; $pcTotalComputadorInfra = 0; $pcRenovarNotebookInfra = 0; $pcRenovarComputadorInfra = 0;
foreach ($inventarioPcInfra as $filaInv) {
    if (!$filaInv['equipo']) continue;
    $esNbI = (clasificarEquipoInfra($filaInv['equipo']) === 'notebook');
    if ($esNbI) $pcTotalNotebookInfra++; else $pcTotalComputadorInfra++;
    $camI = (($filaInv['usuario']['_pc_revision'] ?? '') === 'cambio');
    if ($camI) { if ($esNbI) $pcRenovarNotebookInfra++; else $pcRenovarComputadorInfra++; }
}

$encargado = 'Sin registrar';
foreach ($usuariosSucursal as $u) {
    $cargoKey = normalizarSucursalInfra($u['cargo'] ?? '');
    if (strpos($cargoKey, 'jefe') !== false || strpos($cargoKey, 'gerente') !== false || strpos($cargoKey, 'supervisor') !== false) {
        $encargado = datoInfra($u['cargo'] ?? 'Encargado');
        break;
    }
}

$enlacePrincipal = null;
$enlaceRespaldo = null;
foreach ($enlacesSucursal as $enl) {
    $config = normalizarSucursalInfra($enl['configuracion'] ?? '');
    if (!$enlacePrincipal && strpos($config, 'principal') !== false) $enlacePrincipal = $enl;
    if (!$enlaceRespaldo && strpos($config, 'respaldo') !== false) $enlaceRespaldo = $enl;
}
if (!$enlacePrincipal && $enlacesSucursal) $enlacePrincipal = $enlacesSucursal[0];
if (!$enlaceRespaldo && count($enlacesSucursal) > 1) $enlaceRespaldo = $enlacesSucursal[1];

$firewall = null;
$switches = [];
$aps = [];
$ups = [];
/*
   Qué es cada equipo de red. El inventario de red (redes.php) guarda el tipo
   escrito: "Firewall", "Switch", "Punto de acceso", "Monitoreo".

   Ojo con los puntos de acceso: antes esto los buscaba con strpos($tipo, 'ap'),
   y "punto de acceso" no contiene "ap", así que las sucursales mostraban cero
   puntos de acceso aunque tuvieran cincuenta cargados. Ahora se comparan las
   palabras completas.
*/
function esTipoRedInfra(string $tipoNormalizado, array $palabras): bool {
    foreach ($palabras as $palabra) {
        if ($tipoNormalizado === $palabra) return true;
        if (preg_match('/\b' . preg_quote($palabra, '/') . '\b/', $tipoNormalizado)) return true;
    }
    return false;
}

foreach ($redesSucursal as $red) {
    $tipo = normalizarSucursalInfra($red['tipo_equipo'] ?? '');
    if (!$firewall && esTipoRedInfra($tipo, ['firewall', 'fw'])) $firewall = $red;
    if (esTipoRedInfra($tipo, ['switch'])) $switches[] = $red;
    if (esTipoRedInfra($tipo, ['punto de acceso', 'access point', 'ap', 'wifi', 'unifi'])) $aps[] = $red;
    if (esTipoRedInfra($tipo, ['ups', 'energia'])) $ups[] = $red;
}

$impOperativas = 0;
foreach ($impresorasSucursal as $imp) {
    $estado = normalizarSucursalInfra($imp['estado'] ?? '');
    if ((int)($imp['mal_estado'] ?? 0) !== 1 && ($estado === '' || strpos($estado, 'activo') !== false || strpos($estado, 'oper') !== false)) {
        $impOperativas++;
    }
}

$ultimaRevision = 'Sin registrar';
$fechas = array_filter(array_merge(
    array_column($enlacesSucursal, 'fecha_registro'),
    array_column($redesSucursal, 'fecha_registro')
));
if ($fechas) {
    rsort($fechas);
    $ultimaRevision = fechaInfra($fechas[0]);
}

$datosEncargado = infraAdminValor($infraAdmin, 'encargado', $encargado);
$datosEstado = infraAdminValor($infraAdmin, 'estado', count($usuariosSucursal) || count($equiposSucursal) ? 'ACTIVO' : 'SIN ACTIVIDAD');
$datosDireccion = infraAdminValor($infraAdmin, 'direccion', 'Sin registrar');
$datosRevision = infraAdminValor($infraAdmin, 'ultima_revision', $ultimaRevision);

$internetPrincipalTipo = infraAdminValor($infraAdmin, 'principal_tipo', datoInfra($enlacePrincipal['tipo_enlace'] ?? ''));
$internetPrincipalProveedor = infraAdminValor($infraAdmin, 'principal_proveedor', datoInfra($enlacePrincipal['servicio'] ?? ''));
$internetPrincipalVelocidad = infraAdminValor($infraAdmin, 'principal_velocidad', trim(datoInfra($enlacePrincipal['velocidad_bajada'] ?? '') . ' / ' . datoInfra($enlacePrincipal['velocidad_subida'] ?? '')));
$internetPrincipalIp = infraAdminValor($infraAdmin, 'principal_ip', 'Sin registrar');
$internetRespaldoTipo = infraAdminValor($infraAdmin, 'respaldo_tipo', datoInfra($enlaceRespaldo['tipo_enlace'] ?? ''));
$internetRespaldoProveedor = infraAdminValor($infraAdmin, 'respaldo_proveedor', datoInfra($enlaceRespaldo['servicio'] ?? ''));
$internetRespaldoVelocidad = infraAdminValor($infraAdmin, 'respaldo_velocidad', trim(datoInfra($enlaceRespaldo['velocidad_bajada'] ?? '') . ' / ' . datoInfra($enlaceRespaldo['velocidad_subida'] ?? '')));
$internetRespaldoIp = infraAdminValor($infraAdmin, 'respaldo_ip', 'Sin registrar');
$internetFirewall = infraAdminValor($infraAdmin, 'firewall', $firewall ? trim(($firewall['marca'] ?? '') . ' ' . ($firewall['modelo'] ?? '')) : 'Sin registrar');
$internetSwitches = infraAdminValor($infraAdmin, 'switches', (string)count($switches));
$redBocas = infraAdminValor($infraAdmin, 'bocas', '');
$puntosRedTotal = trim((string)($informeTecnico['puntos_red_total'] ?? ''));
$puntosRedNoOperativos = trim((string)($informeTecnico['puntos_red_no_operativos'] ?? ''));
$puntosElectricosTotal = trim((string)($informeTecnico['puntos_electricos_total'] ?? ''));
$puntosElectricosNoOperativos = trim((string)($informeTecnico['puntos_electricos_no_operativos'] ?? ''));
$pcProblemas = trim((string)($informeTecnico['pc_problemas'] ?? ''));
$pcPerifericos = trim((string)($informeTecnico['pc_perifericos'] ?? ''));
$pcRequerimiento = trim((string)($informeTecnico['pc_requerimiento'] ?? ''));
$redRequerimiento = trim((string)($informeTecnico['red_requerimiento'] ?? ''));
$wifiRequerimiento = trim((string)($informeTecnico['wifi_requerimiento'] ?? ''));
$wifiProblemas = trim((string)($informeTecnico['wifi_problemas'] ?? ''));
$wifiProblemasLineas = $wifiProblemas !== '' ? array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $wifiProblemas)), fn($l) => $l !== '')) : [];
$impresionRequerimiento = trim((string)($informeTecnico['impresion_requerimiento'] ?? ''));
$impresionProblemas = trim((string)($informeTecnico['impresion_problemas'] ?? ''));

$impresion1Modelo = infraAdminValor($infraAdmin, 'impresora1_modelo', datoInfra($impresorasSucursal[0]['modelo'] ?? ''));
$impresion1Ubicacion = infraAdminValor($infraAdmin, 'impresora1_ubicacion', datoInfra($impresorasSucursal[0]['ubicacion_fisica'] ?? ''));
$impresion2Modelo = infraAdminValor($infraAdmin, 'impresora2_modelo', datoInfra($impresorasSucursal[1]['modelo'] ?? ''));
$impresion2Ubicacion = infraAdminValor($infraAdmin, 'impresora2_ubicacion', datoInfra($impresorasSucursal[1]['ubicacion_fisica'] ?? ''));
$impresionEstado = infraAdminValor($infraAdmin, 'impresion_estado', $impOperativas . ' operativa(s)');
$impresionIp = infraAdminValor($infraAdmin, 'ip_principal', datoInfra($impresorasSucursal[0]['ip'] ?? ''));

$wifiControladora = infraAdminValor($infraAdmin, 'controladora', count($aps) ? 'UniFi Network' : 'Sin registrar');
$wifiAp = infraAdminValor($infraAdmin, 'ap_instalados', (string)count($aps));
$wifiModelo = infraAdminValor($infraAdmin, 'modelo', $aps ? datoInfra(($aps[0]['marca'] ?? '') . ' ' . ($aps[0]['modelo'] ?? '')) : 'Sin registrar');
$wifiSsidPrincipal = infraAdminValor($infraAdmin, 'ssid_principal', 'Sin registrar');
$wifiSsidVisitas = infraAdminValor($infraAdmin, 'ssid_visitas', 'Sin registrar');
$wifiSsidBodega = infraAdminValor($infraAdmin, 'ssid_bodega', 'Sin registrar');
$wifiCobertura = infraAdminValor($infraAdmin, 'cobertura', 'Sin registrar');
$wifiEstado = infraAdminValor($infraAdmin, 'estado_wifi', count($aps) ? 'Registrado' : 'Pendiente');

$camarasCantidad = infraAdminValor($infraAdmin, 'camaras_conectadas', (string)count($camarasSucursal));
$camarasNvr = infraAdminValor($infraAdmin, 'nvr_marca', datoInfra($camarasSucursal[0]['marca_modelo'] ?? ''));
$camarasGrabacion = infraAdminValor($infraAdmin, 'grabacion', 'Sin registrar');
$camarasRetencion = infraAdminValor($infraAdmin, 'retencion', 'Sin registrar');
$camarasEstado = infraAdminValor($infraAdmin, 'estado_camaras', count($camarasSucursal) ? 'Operativo' : 'Sin cámaras registradas');
$camarasChips = infraAdminValor($infraAdmin, 'chips_camara', (string)count($chipsSucursal));
$camarasTotal = infraAdminValor($infraAdmin, 'camaras_total', (string)count($camarasSucursal));
$camarasMalas = infraAdminValor($infraAdmin, 'camaras_malas', '');
$camarasRequerimiento = trim((string)($infraAdmin['camaras_requerimiento'] ?? ''));
$camarasProblemas = trim((string)($infraAdmin['camaras_problemas'] ?? ''));
$camarasProblemasLineas = $camarasProblemas !== '' ? array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $camarasProblemas)), fn($l) => $l !== '')) : [];
$observacionesTexto = trim((string)($infraAdmin['observaciones'] ?? ''));
$observacionesLineas = $observacionesTexto !== '' ? array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $observacionesTexto)), fn($l) => $l !== '')) : [];

$upsPrincipal = infraAdminValor($infraAdmin, 'ups_principal', $ups ? datoInfra(($ups[0]['marca'] ?? '') . ' ' . ($ups[0]['modelo'] ?? '')) : 'Sin registrar');
$upsRespaldo = infraAdminValor($infraAdmin, 'respaldo_estimado', 'Sin registrar');
$upsBateria = infraAdminValor($infraAdmin, 'estado_bateria', count($ups) ? 'Registrada' : 'Pendiente');
$upsProtegidos = infraAdminValor($infraAdmin, 'equipos_protegidos', ($firewall ? 'Firewall' : 'Sin registrar') . (count($switches) ? ' / Switch' : ''));

$internetItemsFallback = [];
if ($enlacesSucursal && !array_key_exists('principal_tipo', $infraAdmin)) {
    foreach ($enlacesSucursal as $idx => $enl) {
        $bajada = trim((string)($enl['velocidad_bajada'] ?? ''));
        $subida = trim((string)($enl['velocidad_subida'] ?? ''));
        $internetItemsFallback[] = [
            'nombre' => datoInfra($enl['configuracion'] ?? '', 'Enlace ' . ($idx + 1)),
            'tipo' => datoInfra($enl['tipo_enlace'] ?? '', ''),
            'proveedor' => datoInfra($enl['servicio'] ?? ($enl['proveedor'] ?? ''), ''),
            'velocidad' => trim($bajada . ($subida !== '' ? ' / ' . $subida : '')),
            'ip_publica' => datoInfra($enl['ip_publica'] ?? '', ''),
        ];
    }
} else {
    foreach ([
        ['Enlace principal', $internetPrincipalTipo, $internetPrincipalProveedor, $internetPrincipalVelocidad, $internetPrincipalIp],
        ['Enlace respaldo', $internetRespaldoTipo, $internetRespaldoProveedor, $internetRespaldoVelocidad, $internetRespaldoIp],
    ] as $enlaceLegacy) {
        if (!array_filter(array_slice($enlaceLegacy, 1), 'valorInfraUtil')) continue;
        $internetItemsFallback[] = [
            'nombre' => $enlaceLegacy[0],
            'tipo' => $enlaceLegacy[1],
            'proveedor' => $enlaceLegacy[2],
            'velocidad' => $enlaceLegacy[3],
            'ip_publica' => $enlaceLegacy[4],
        ];
    }
}
$internetItems = filtrarItemsInfra(infraAdminColeccion($infraAdmin, 'internet_items', $internetItemsFallback));

/* --- Infraestructura: un solo listado de equipos de red (switch, firewall,
       router o lo que haya). Se parte de redes_equipos y desde ahí se agrega
       o se quita desde el maestro, igual que los enlaces. --- */
/*
   Acá va el equipamiento de red del sitio SIN los puntos de acceso: el firewall,
   los switches, el router, lo de monitoreo. Los puntos de acceso quedan fuera a
   propósito porque tienen su propia tarjeta (UniFi / WiFi) y porque son muchos:
   en Valle Grande son 50, y metidos acá dejaban la planilla con 51 filas para
   editar, imposible de mirar. El detalle completo está en el inventario de red,
   con el botón de arriba.
*/
$redItemsFallback = [];
foreach ($redesSucursal as $idxRed => $redEquipo) {
    $tipoDelEquipo = normalizarSucursalInfra($redEquipo['tipo_equipo'] ?? '');
    if (esTipoRedInfra($tipoDelEquipo, ['punto de acceso', 'access point', 'ap', 'wifi', 'unifi'])) continue;

    $marcaRedEquipo = trim((string)($redEquipo['marca'] ?? ''));
    $modeloRedEquipo = trim((string)($redEquipo['modelo'] ?? ''));
    /* Los datos que sirven cuando hay que ir a ver el equipo: cómo se llama,
       en qué IP se administra, su serie y con qué versión está. Vienen del
       inventario de red (redes_equipos). */
    $redItemsFallback[] = [
        'nombre' => trim((string)($redEquipo['nombre'] ?? '')),
        'tipo' => trim((string)($redEquipo['tipo_equipo'] ?? '')),
        'modelo' => preg_replace('/\s+/', ' ', trim($marcaRedEquipo . ' ' . $modeloRedEquipo)),
        'ip' => trim((string)($redEquipo['ip_gestion'] ?? '')),
        'serie' => trim((string)($redEquipo['numero_serie'] ?? '')),
        'version' => trim((string)($redEquipo['firmware'] ?? '')),
        'bocas' => '',
        'estado' => trim((string)($redEquipo['observaciones'] ?? '')),
    ];
}
$redItems = filtrarItemsInfra(infraAdminColeccion($infraAdmin, 'red_items', $redItemsFallback));
$redColumnasPropias = columnasPropiasInfra($infraAdmin, 'red_columnas');

/* --- Puntos de red y eléctricos no operativos: un listado por tipo. La
       cantidad que va al informe es la cantidad de filas del listado. --- */
$puntosRedItems = filtrarItemsInfra(infraAdminColeccion($infraAdmin, 'puntos_red_items', []));
$puntosElectricosItems = filtrarItemsInfra(infraAdminColeccion($infraAdmin, 'puntos_electricos_items', []));
$puntosRedNoOperativos = (string)sumaMalosInfra($puntosRedItems);
$puntosElectricosNoOperativos = (string)sumaMalosInfra($puntosElectricosItems);
$puntosRedColumnas = columnasPropiasInfra($infraAdmin, 'puntos_red_columnas');
$puntosElectricosColumnas = columnasPropiasInfra($infraAdmin, 'puntos_electricos_columnas');

$impresionItemsFallback = [];
foreach ($impresorasSucursal as $idx => $imp) {
    $vidaUtilCopias = (int)($imp['vida_util_copias'] ?? 0);
    $ultimoContador = (int)($imp['ultimo_contador'] ?? 0);
    $vidaUtilPct = $vidaUtilCopias > 0 ? min(100, max(0, (int)round($ultimoContador / $vidaUtilCopias * 100))) . '%' : '';
    $impresionItemsFallback[] = [
        'nombre' => datoInfra($imp['modelo'] ?? '', 'Impresora ' . ($idx + 1)),
        'tipo' => trim((string)($imp['tipo_uso'] ?? '')),
        'ubicacion' => datoInfra($imp['ubicacion_fisica'] ?? '', ''),
        'estado' => datoInfra($imp['estado'] ?? '', (int)($imp['mal_estado'] ?? 0) === 1 ? 'Revisar' : 'Operativa'),
        'ip' => datoInfra($imp['ip'] ?? '', ''),
        'fecha_compra' => trim((string)($imp['fecha_compra'] ?? '')),
        'vida_util' => $vidaUtilPct,
    ];
}
if (!$impresionItemsFallback) {
    foreach ([
        [$impresion1Modelo, $impresion1Ubicacion, $impresionEstado, $impresionIp],
        [$impresion2Modelo, $impresion2Ubicacion, $impresionEstado, ''],
    ] as $impresoraLegacy) {
        if (!array_filter($impresoraLegacy, 'valorInfraUtil')) continue;
        $impresionItemsFallback[] = [
            'nombre' => $impresoraLegacy[0],
            'ubicacion' => $impresoraLegacy[1],
            'estado' => $impresoraLegacy[2],
            'ip' => $impresoraLegacy[3],
            'fecha_compra' => '',
        ];
    }
}
$impresionGuardadosRaw = (isset($infraAdmin['impresion_items']) && is_array($infraAdmin['impresion_items'])) ? array_values($infraAdmin['impresion_items']) : null;
if (!empty($impresionGuardadosRaw)) {
    $impresionMerge = [];
    foreach ($impresionGuardadosRaw as $idxImpMerge => $itemImpGuardado) {
        if (!is_array($itemImpGuardado)) continue;
        $baseImp = $impresionItemsFallback[$idxImpMerge] ?? [];
        foreach ($itemImpGuardado as $kImp => $vImp) {
            if (trim((string)$vImp) !== '') $baseImp[$kImp] = $vImp;
        }
        $impresionMerge[] = $baseImp;
    }
    $impresionItems = filtrarItemsInfra($impresionMerge);
} else {
    $impresionItems = filtrarItemsInfra($impresionItemsFallback);
}
$fechasCompraImpresoraInfra = [];
foreach ($impresorasSucursal as $impresoraInfra) {
    $modeloKeyInfra = normalizarSucursalInfra($impresoraInfra['modelo'] ?? '');
    if ($modeloKeyInfra !== '') $fechasCompraImpresoraInfra[$modeloKeyInfra] = trim((string)($impresoraInfra['fecha_compra'] ?? ''));
}
foreach ($impresionItems as &$impresionItemInfra) {
    if (trim((string)($impresionItemInfra['fecha_compra'] ?? '')) !== '') continue;
    $modeloKeyInfra = normalizarSucursalInfra($impresionItemInfra['nombre'] ?? '');
    if ($modeloKeyInfra !== '' && isset($fechasCompraImpresoraInfra[$modeloKeyInfra])) {
        $impresionItemInfra['fecha_compra'] = $fechasCompraImpresoraInfra[$modeloKeyInfra];
    }
}
unset($impresionItemInfra);

/*
   Los puntos de acceso salen del inventario de red. Ojo con dos cosas de esa
   tabla: el NOMBRE del equipo ya dice dónde está puesto ("BODEGA PUERTO 6",
   "PASILLO SM 01 DESPACHO"), así que ese es la ubicación; y OBSERVACIONES dice de
   qué switch y puerto cuelga, que es lo que sirve para ir a buscarlo. Antes esto
   leía 'ubicacion' y 'ssid', columnas que redes_equipos no tiene, y las filas
   salían todas vacías.
*/
$wifiItemsFallback = [];
foreach ($aps as $idx => $ap) {
    $nombreAp = trim((string)($ap['nombre'] ?? ''));
    $wifiItemsFallback[] = [
        'nombre' => datoInfra($nombreAp !== '' ? $nombreAp : ($ap['tipo_equipo'] ?? ''), 'Punto WiFi ' . ($idx + 1)),
        'tipo' => datoInfra($ap['tipo_equipo'] ?? '', 'Punto de acceso'),
        'modelo' => datoInfra(preg_replace('/\s+/', ' ', trim(($ap['marca'] ?? '') . ' ' . ($ap['modelo'] ?? ''))), ''),
        'ssid' => '',
        'proposito' => '',
        'calidad' => datoInfra($ap['firmware'] ?? '', ''),
        'ubicacion' => datoInfra($nombreAp, ''),
        /* Sin cantidad: cada fila es un equipo, así el contador de la tarjeta da
           el número real de puntos de acceso. */
        'cantidad' => '',
        'estado' => datoInfra($ap['observaciones'] ?? '', 'Registrado'),
    ];
}
if (!$wifiItemsFallback && array_filter([$wifiModelo, $wifiSsidPrincipal, $wifiCobertura], 'valorInfraUtil')) {
    $wifiItemsFallback[] = [
        'nombre' => 'Red principal',
        'tipo' => 'WiFi / AP',
        'modelo' => $wifiModelo,
        'ssid' => $wifiSsidPrincipal,
        'proposito' => '',
        'calidad' => $wifiCobertura,
        'ubicacion' => $wifiCobertura,
        'estado' => $wifiEstado,
    ];
}
$wifiItems = filtrarItemsInfra(infraAdminColeccion($infraAdmin, 'wifi_items', $wifiItemsFallback));

/* Las cámaras salen del maestro (camaras.php), no del JSON de la sucursal: es
   la misma información en los dos lados. */
$camarasItems = [];
foreach ($camarasSucursal as $cam) {
    $camarasItems[] = [
        'cam_id' => (string)($cam['id'] ?? ''),
        'ubicacion' => trim((string)($cam['ubicacion'] ?? '')),
        'marca_modelo' => trim((string)($cam['marca_modelo'] ?? '')),
        'tipo_equipo' => trim((string)($cam['tipo_equipo'] ?? '')),
        'estado' => trim((string)($cam['estado'] ?? '')),
        'ip' => trim((string)($cam['ip_url'] ?? '')),
    ];
}

/* --- Credenciales de las cámaras: se leen del maestro (camaras.php), no se
       editan acá. Se muestran solo a quien puede editar la infraestructura, y
       además del acceso de cada cámara va el de la cuenta (Ezviz), que es con
       el que se entra a verlas. --- */
$credencialesCamarasInfra = [];
foreach ($camarasSucursal as $cam) {
    $credencialesCamarasInfra[] = [
        'id' => (string)($cam['id'] ?? ''),
        'nombre' => datoInfra($cam['nombre'] ?? '', 'Sin nombre'),
        'usuario' => trim((string)($cam['usuario_acceso'] ?? '')),
        'clave' => $puedeEditarInfra ? descifrarClaveCamara($cam['clave_enc'] ?? '') : '',
        'tiene_clave' => trim((string)($cam['clave_enc'] ?? '')) !== '',
    ];
}
/* La cuenta con la que se entra a ver las cámaras: va en una línea aparte,
   porque no es una cámara y no tiene ubicación ni IP. Solo se muestra si la
   sucursal tiene cámaras de esa marca. */
$cuentaCamaraInfra = null;
$marcaCuentaInfra = '';
$marcasCamarasInfra = [];
foreach ($camarasSucursal as $cam) {
    $marcaCam = normalizarSucursalInfra($cam['marca_modelo'] ?? '');
    if ($marcaCam !== '') $marcasCamarasInfra[$marcaCam] = true;
}
foreach ($camaras as $cam) {
    if ($cuentaCamaraInfra || !esCuentaCamaraInfra($cam)) continue;
    /* De "A-Inicio de sesion Ezviz" queda "ezviz", que es lo que se compara
       contra las marcas de las cámaras de la sucursal. */
    $marcaCuenta = normalizarSucursalInfra($cam['marca_modelo'] ?? '');
    $marcaCuenta = str_replace(['a inicio de sesion', 'inicio de sesion'], '', $marcaCuenta);
    $marcaCuenta = trim(preg_replace('/\s+/', ' ', $marcaCuenta));
    if ($marcaCuenta !== '' && !isset($marcasCamarasInfra[$marcaCuenta])) continue;
    $marcaCuentaInfra = $marcaCuenta;
    $cuentaCamaraInfra = [
        'id' => (string)($cam['id'] ?? ''),
        'nombre' => datoInfra($cam['nombre'] ?? '', 'Sin usuario'),
        'marca' => datoInfra($cam['marca_modelo'] ?? '', 'Cuenta'),
        'clave' => $puedeEditarInfra ? descifrarClaveCamara($cam['clave_enc'] ?? '') : '',
        'tiene_clave' => trim((string)($cam['clave_enc'] ?? '')) !== '',
    ];
}


/* Cada fila es la misma cámara del maestro, así que la clave va en la propia
   fila: la de mostrar con el texto y la del editor con el valor real. */
$camarasItemsVista = $camarasItems;
$camarasItemsEditor = $camarasItems;
foreach ($camarasItems as $idxCam => $itemCam) {
    $credCam = $credencialesCamarasInfra[$idxCam] ?? null;
    $camarasItemsVista[$idxCam]['cam_clave'] = $credCam ? claveTextoCamaraInfra($credCam, $puedeEditarInfra) : '';
    $camarasItemsEditor[$idxCam]['cam_clave'] = ($credCam && $puedeEditarInfra) ? $credCam['clave'] : '';
}

/* Los contadores de las tarjetas salen de los listados. Si un listado está
   vacío se respeta el número que hubiera quedado guardado a mano. */
if ($camarasItems) $camarasTotal = (string)count($camarasItems);

/* En WiFi cada fila puede representar varios equipos iguales, así que el
   total es la suma de las cantidades (una fila sin cantidad cuenta como 1). */
$wifiTotalEquipos = 0;
foreach ($wifiItems as $itemWifiSuma) {
    $cantidadWifi = (int)preg_replace('/\D+/', '', (string)($itemWifiSuma['cantidad'] ?? ''));
    $wifiTotalEquipos += $cantidadWifi > 0 ? $cantidadWifi : 1;
}

$upsItemsFallback = [];
foreach ($ups as $idx => $upsRow) {
    $upsItemsFallback[] = [
        'nombre' => datoInfra($upsRow['nombre'] ?? ($upsRow['tipo_equipo'] ?? ''), 'UPS ' . ($idx + 1)),
        'modelo' => datoInfra(trim(($upsRow['marca'] ?? '') . ' ' . ($upsRow['modelo'] ?? '')), ''),
        'ubicacion' => datoInfra($upsRow['ubicacion'] ?? '', ''),
        'respaldo' => datoInfra($upsRow['respaldo'] ?? '', ''),
        'equipos_protegidos' => '',
        'estado' => datoInfra($upsRow['estado'] ?? '', 'Registrada'),
    ];
}
if (!$upsItemsFallback && array_filter([$upsPrincipal, $upsRespaldo, $upsProtegidos], 'valorInfraUtil')) {
    $upsItemsFallback[] = [
        'nombre' => 'UPS principal',
        'modelo' => $upsPrincipal,
        'ubicacion' => '',
        'respaldo' => $upsRespaldo,
        'equipos_protegidos' => $upsProtegidos,
        'estado' => $upsBateria,
    ];
}
$upsItems = filtrarItemsInfra(infraAdminColeccion($infraAdmin, 'ups_items', $upsItemsFallback));
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Vista Sucursal - Sucursales</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/estilos.css">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
    <style>
        :root{--black:#0b0b0b;--yellow:#ffc107;--blue:#1e9bf0;--red:#ef4444;--green:#16a34a;--purple:#7c3aed;--cyan:#18a7b8;--bg:#dbe2ec;--line:#e5e7eb;--muted:#60708a;}
        *{box-sizing:border-box}
        body{margin:0;background:var(--bg);color:#071327;overflow:hidden}
        .main-content{height:100vh;display:flex;flex-direction:column;overflow:hidden;background:var(--bg)}
        .branch-topbar{height:96px;background:#fff;border-bottom:1px solid #d9dee7;display:flex;align-items:center;justify-content:space-between;gap:22px;padding:0 32px;flex:0 0 auto}
        .branch-title h1{margin:0;font-size:34px;letter-spacing:.4px;text-transform:uppercase;font-weight:900;color:#050505}
        .branch-title p{margin:5px 0 0;color:#3b4c68;font-size:14px;font-weight:700}
        .branch-tools{display:flex;align-items:center;justify-content:flex-end;gap:10px;min-width:0}
        .branch-search{position:relative;width:min(520px,42vw);flex:0 0 auto}
        .branch-search i{position:absolute;left:18px;top:50%;transform:translateY(-50%);font-size:20px;color:#53627a;z-index:2}
        .branch-search input{width:100%;height:56px;border-radius:999px;border:1px solid #cfd6e2;background:#fff;padding:0 18px 0 54px;font-size:15px;font-weight:900;color:#152033;outline:none;box-shadow:0 8px 22px rgba(7,19,39,.06)}
        .branch-search input:focus{border-color:var(--yellow);box-shadow:0 0 0 4px rgba(255,193,7,.18),0 10px 24px rgba(7,19,39,.08)}
        .branch-results{position:absolute;left:0;right:0;top:64px;background:#fff;border:1px solid #e8ebf2;border-radius:16px;box-shadow:0 18px 40px rgba(7,19,39,.18);display:none;overflow:hidden;z-index:50;max-height:360px;overflow-y:auto}
        .branch-result{padding:13px 16px;border-bottom:1px solid #eef1f5;cursor:pointer;display:flex;align-items:center;justify-content:space-between;gap:12px}
        .branch-result:hover{background:#fff8df}
        .branch-result b{display:block;font-size:13px;font-weight:900}
        .branch-result small{display:block;margin-top:3px;color:#68758b;font-size:11px;font-weight:800}
        .branch-result span{background:#111;color:var(--yellow);border-radius:999px;padding:5px 9px;font-size:10px;font-weight:900;text-transform:uppercase}
        .page-content{height:calc(100vh - 96px);overflow:auto;padding:26px 30px 44px}
        .empty-state{min-height:calc(100vh - 160px);width:100%;display:flex;align-items:center;justify-content:center}
        .empty-card{width:min(780px,96%);margin:0 auto;background:#fff;border-radius:24px;border-top:7px solid var(--yellow);box-shadow:0 18px 45px rgba(7,19,39,.10);padding:36px;text-align:center}
        .empty-icon{width:78px;height:78px;border-radius:50%;background:#111;color:var(--yellow);display:flex;align-items:center;justify-content:center;margin:0 auto 18px;font-size:30px}
        .empty-card h2{margin:0;font-size:25px;font-weight:900}
        .empty-card p{margin:9px auto 22px;max-width:560px;color:#617089;font-size:13px;font-weight:800;line-height:1.35}
        .empty-card .branch-search{width:100%;margin:0 auto;text-align:left}
        .empty-card .branch-search input{height:62px;border:2px solid #111;border-radius:18px}
        .infra-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px;align-items:start;grid-auto-rows:max-content}
        .infra-wide-row{grid-column:1/-1;width:min(820px,100%);justify-self:start;min-width:0}
        .infra-wide-row .infra-card{width:100%}
        .infra-column-stack{display:flex;min-width:0;flex-direction:column;gap:16px}
        .infra-grid.is-masonry{display:block}
        .infra-masonry{display:flex;gap:14px;align-items:flex-start}
        .infra-masonry-col{flex:1 1 0;min-width:0;display:flex;flex-direction:column;gap:14px}
        .infra-masonry-col>.infra-card{flex:0 0 auto;min-height:0;display:flex;flex-direction:column}
        .infra-card.cyan{border-top-color:var(--cyan)}
        .infra-card.cyan .infra-head>i,.infra-card.cyan .infra-head h2{color:var(--cyan)}
        @media(max-width:1100px){.infra-masonry{flex-direction:column}}
        .infra-grid.has-workspace{display:block}
        .infra-workspace{display:flex;gap:20px;align-items:flex-start}
        .infra-cards-pane{display:flex;flex-direction:column;gap:16px;flex:0 0 50%;max-width:760px;min-width:0;margin-left:auto}
        .infra-cards-pane .infra-card{width:100%}
        .infra-editor-pane{display:none;flex:1 1 auto;min-width:0;position:sticky;top:16px;align-self:flex-start}
        .infra-workspace.editor-open .infra-editor-pane{display:block}
        .infra-card.is-maestro-active{box-shadow:0 0 0 2px var(--red),0 8px 18px rgba(7,19,39,.08)}
        @media(max-width:1100px){.infra-workspace{flex-direction:column}.infra-cards-pane{flex:1 1 auto;max-width:none;margin-left:0;width:100%}.infra-editor-pane{position:static;width:100%}.maestro{min-height:0;max-height:none}}
        .maestro-modal{position:fixed;inset:0;z-index:1000;display:none;align-items:center;justify-content:center;padding:24px}
        .maestro-modal.is-open{display:flex}
        .maestro-modal-backdrop{position:absolute;inset:0;background:rgba(15,23,42,.55)}
        .maestro-modal-dialog{position:relative;width:min(720px,100%);max-height:calc(100vh - 48px);display:flex}
        .maestro-modal-dialog.ancho{width:min(1060px,100%)}
        body.maestro-abierto{overflow:hidden}
        .maestro{background:#fff;border:1px solid #e8edf5;border-top:4px solid var(--red);border-radius:12px;box-shadow:0 24px 60px rgba(7,19,39,.28);overflow:hidden;display:flex;flex-direction:column;width:100%;max-height:calc(100vh - 48px)}
        .maestro-head{display:flex;align-items:center;gap:8px;padding:9px 14px;border-bottom:1px solid #eef2f6;flex:0 0 auto}
        .maestro-head i{font-size:17px;color:var(--red)}
        .maestro-head h3{margin:0;font-size:14px;font-weight:900;text-transform:uppercase;color:var(--red);flex:1}
        .maestro-close{width:27px;height:27px;border:0;border-radius:7px;background:#f1f3f6;color:#dc3545;cursor:pointer;font-size:12px}
        .maestro-body{padding:11px 14px;flex:1 1 auto;min-height:0;overflow-y:auto}
        .maestro-informe-hint{margin:0 0 12px;padding:9px 11px;border-radius:8px;background:#eef6ff;border-left:3px solid #2374bf;color:#28466b;font-size:10px;font-weight:800;line-height:1.4}
        .maestro-informe-hint i{margin-right:5px;color:#2374bf}
        .maestro-section-title{display:flex;align-items:center;gap:8px;margin:0 0 6px;font-size:10px;font-weight:900;text-transform:uppercase;color:#111;letter-spacing:.4px}
        .maestro-section-title:not(:first-child){margin-top:11px}
        /* Los listados del maestro se editan como una planilla: una fila por
           registro y los nombres de columna una sola vez, arriba. */
        /* Las líneas de la planilla se marcan igual que en una hoja de cálculo:
           el mismo tono en el marco, entre filas y entre columnas. */
        .maestro-tabla{border:1px solid #94a3b8;border-radius:8px;overflow-x:auto;background:#fff}
        .maestro-tabla-head,.maestro-fila{display:grid;align-items:stretch}
        .maestro-tabla-head{background:#eef2f7;border-bottom:1px solid #94a3b8;position:sticky;top:0}
        .maestro-tabla-head span{padding:5px 7px;color:#334155;font-size:8px;font-weight:900;text-transform:uppercase;white-space:nowrap;border-right:1px solid #94a3b8}
        .maestro-tabla-head span:last-child{border-right:0}
        .maestro-fila{border-bottom:1px solid #94a3b8}
        .maestro-fila:last-child{border-bottom:0}
        .maestro-celda{min-width:0;border-right:1px solid #94a3b8;display:flex}
        .maestro-celda:last-child{border-right:0}
        .maestro-celda input,.maestro-celda select{width:100%;min-width:0;border:0;border-radius:0;background:#fff8dc;color:#111;padding:6px 7px;font-size:10px;font-weight:800;outline:none;font-family:inherit;box-sizing:border-box}
        .maestro-celda input:focus,.maestro-celda select:focus{background:#fff3bf;box-shadow:inset 0 0 0 2px #f0b800}
        .maestro-celda.acciones{justify-content:center;align-items:center;background:#fafbfc}
        .maestro-celda input::placeholder{color:#bcc6d3;font-weight:600}
        /* La misma planilla, pero dentro de la tarjeta. */
        .infra-planilla{display:none}
        .infra-card.is-editing .infra-planilla{display:block}
        .infra-card.is-editing .infra-planilla .maestro-tabla{margin-bottom:0}
        .infra-section-internet.is-editing .internet-layer-shell{display:none}
        /* Mientras se edita, la tarjeta muestra la planilla en vez del listado. */
        .infra-card.is-editing .infra-body>.item-list,
        .infra-card.is-editing .infra-body>.network-report-grid,
        .infra-card.is-editing .infra-body>.puntos-detalle{display:none}
        .infra-planilla .maestro-add-enlace{margin-top:7px}
        .celda-tipo{display:flex;align-items:stretch;width:100%;min-width:0}
        .celda-tipo select,.celda-tipo input{flex:1 1 auto;min-width:0}
        .celda-tipo select[hidden],.celda-tipo input[hidden]{display:none}
        /* Casilla que se llena sola: se distingue de las que se escriben. */
        .maestro-celda input.celda-calculada{background:#f1f4f8;color:#334155;cursor:default}
        .maestro-celda input.celda-calculada:focus{background:#f1f4f8;box-shadow:none}
        .maestro-celda.tachado{position:relative;background:#f1f4f8}
        .maestro-celda.tachado input,.maestro-celda.tachado select{visibility:hidden}
        .maestro-celda.tachado::after{content:'';position:absolute;left:9px;right:9px;top:50%;height:2px;background:#c3cdda;border-radius:2px}
        .maestro-col-add{margin-left:auto;border:0;border-radius:6px;background:#111;color:var(--yellow);padding:5px 10px;font-size:9px;font-weight:900;text-transform:uppercase;cursor:pointer;display:inline-flex;align-items:center;gap:5px}
        .maestro-col-add:hover{background:#000}
        .maestro-tabla-head .col-propia{display:flex;align-items:center;gap:3px;padding:2px 4px}
        .col-propia input{flex:1;min-width:0;border:1px solid #cbd5e1;border-radius:5px;background:#fff;color:#111;padding:2px 5px;font:900 8px inherit;text-transform:uppercase;outline:none}
        .col-propia input:focus{border-color:#f0b800}
        .col-propia button{border:0;border-radius:5px;background:#fee2e2;color:#dc2626;width:16px;height:16px;line-height:1;font-size:11px;font-weight:900;cursor:pointer;flex:0 0 16px}
        .maestro-fila-quitar{width:22px;height:22px;border:0;border-radius:6px;background:#fee2e2;color:#dc2626;cursor:pointer;font-size:9px}
        .maestro-empty{margin:0;padding:12px;color:#8490a2;font-size:10px;font-weight:800;text-align:center}
        .maestro-field{display:flex;flex-direction:column;gap:2px;min-width:0}
        .maestro-field.full{grid-column:1/-1}
        .maestro-field span{color:#5f6f86;font-size:8px;font-weight:900;text-transform:uppercase;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .maestro-field input,.maestro-field select,.maestro-field textarea{width:100%;border:1px solid #f0b800;border-radius:6px;background:#fff8dc;color:#111;padding:6px 7px;font-size:10px;font-weight:800;outline:none;font-family:inherit;box-sizing:border-box}
        .maestro-field textarea{min-height:42px;resize:vertical;white-space:pre-wrap;line-height:1.3}
        .maestro-add-enlace{border:1px dashed #f0b800;background:#fffdf3;color:#8b6510;border-radius:8px;padding:7px;font-size:10px;font-weight:900;text-transform:uppercase;cursor:pointer;width:100%;margin-top:8px}
        .maestro-grid-2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:6px}
        .maestro-actions{display:flex;gap:8px;padding:10px 14px;border-top:1px solid #eef2f6;background:#fafbfc;flex:0 0 auto}
        .maestro-save{flex:1;border:0;border-radius:8px;background:var(--yellow);color:#111;padding:9px;font-size:11px;font-weight:900;text-transform:uppercase;cursor:pointer}
        .maestro-cancel{border:1px solid #e2e6ee;border-radius:8px;background:#fff;color:#5f6f86;padding:9px 14px;font-size:11px;font-weight:900;text-transform:uppercase;cursor:pointer}
        .infra-card{background:#fff;border:1px solid #c4cddd;border-top:4px solid #111;border-radius:8px;box-shadow:0 4px 14px rgba(7,19,39,.10);overflow:hidden;min-height:0}
        .infra-card.blue{border-top-color:var(--blue)} .infra-card.red{border-top-color:var(--red)} .infra-card.purple{border-top-color:var(--purple)} .infra-card.green{border-top-color:var(--green)} .infra-card.yellow{border-top-color:var(--yellow)}
        .infra-head{min-height:58px;padding:0 18px;border-bottom:1px solid #eef2f6;display:flex;align-items:center;gap:9px;background:#fff;flex-wrap:wrap}
        .infra-head>i{font-size:21px;color:#111}.infra-card.blue .infra-head>i,.infra-card.blue .infra-head h2{color:var(--blue)}.infra-card.red .infra-head>i,.infra-card.red .infra-head h2{color:var(--red)}.infra-card.purple .infra-head>i,.infra-card.purple .infra-head h2{color:var(--purple)}.infra-card.green .infra-head>i,.infra-card.green .infra-head h2{color:var(--green)}.infra-card.yellow .infra-head>i,.infra-card.yellow .infra-head h2{color:#d89b00}
        .infra-head h2{margin:0;font-size:16px;font-weight:900;text-transform:uppercase;letter-spacing:.1px;line-height:1.15}
        .infra-actions{margin-left:auto;display:flex;align-items:center;justify-content:flex-end;gap:5px}
        /* El enlace al inventario de red, al lado del título de Infraestructura. */
        .infra-link-red{
            margin-left:auto;display:inline-flex;align-items:center;gap:6px;height:26px;padding:0 10px;
            border:1px solid #cfd6de;border-radius:6px;background:#fff;color:#0b5ed7;
            font-size:9.5px;font-weight:900;text-transform:uppercase;letter-spacing:.2px;
            text-decoration:none;white-space:nowrap;flex:0 0 auto;
        }
        .infra-link-red i{font-size:9px!important;color:inherit!important}
        .infra-link-red:hover{background:#0b5ed7;border-color:#0b5ed7;color:#fff}
        /* Si además está el botón de agregar, ese se corre a la derecha y el enlace
           deja de empujarlo. */
        .infra-link-red + .infra-actions{margin-left:8px}
        .infra-edit{margin-left:auto;background:#111;color:var(--yellow);height:26px;border-radius:6px;padding:0 9px;display:inline-flex;align-items:center;gap:5px;text-decoration:none;font-size:9px;font-weight:900;text-transform:uppercase;border:0;cursor:pointer;flex:0 0 auto;letter-spacing:.2px}
        .infra-actions .infra-edit{margin-left:0}
        .infra-edit i,.infra-inline-add i,.infra-inline-cancel i{font-size:9px!important;color:inherit!important}
        .infra-inline-cancel{height:26px!important;font-size:9px}
        .infra-body{padding:13px 18px 15px}
        .kv{display:grid;grid-template-columns:minmax(96px,.78fr) minmax(0,1fr);gap:12px;padding:8px 0;border-bottom:1px solid #edf2f7;align-items:start}
        .kv:last-child{border-bottom:0}
        .kv span{font-size:12px;color:#0e2250;font-weight:900;line-height:1.2}
        .kv b{text-align:right;font-size:12px;font-weight:900;color:#111;line-height:1.25;word-break:break-word}
        .ok{color:#09912f!important}.bad{color:#dc2626!important}.warn{color:#f97316!important}.muted{color:#6b7280!important}
        .metric-row{display:grid;grid-template-columns:repeat(4,1fr);gap:0;min-height:32px;margin:0 -4px 7px}
        .mini-metric{display:flex;align-items:center;justify-content:center;gap:5px;text-align:center;border-right:1px solid #dfe4ec;padding:0 6px}.mini-metric:last-child{border-right:0}
        .mini-metric span{display:block;color:#0e2250;font-size:9px;font-weight:900;white-space:nowrap}.mini-metric b{display:block;margin:0;font-size:15px;font-weight:900}
        .section-title{margin:8px 0 10px;color:#1260b5;font-size:13px;font-weight:900;text-transform:uppercase}
        .mini-table{width:100%;border-collapse:collapse;font-size:12px}
        .mini-table th{background:#f6f8fb;color:#0e2250;text-align:left;font-size:10px;text-transform:uppercase;padding:8px;border-bottom:1px solid #e5e9f0}
        .mini-table td{padding:7px 8px;border-bottom:1px dashed #e0e5ed;font-weight:800;line-height:1.2}
        /* Inventario compacto: una línea por equipo y grilla completa, como una
           planilla. Lo que no cabe se corta y se lee en el title. */
        .pc-list-scroll{max-height:176px;overflow-y:auto;overflow-x:hidden;scrollbar-gutter:stable;border-bottom:1px solid #edf2f7}
        .pc-list-scroll .mini-table{table-layout:fixed;margin:0;font-size:11px}
        .pc-list-scroll .mini-table th{padding:3px 6px;font-size:8px;border-right:1px solid #dde4ee}
        .pc-list-scroll .mini-table td{padding:2px 6px;line-height:1.35;border-bottom:1px solid #eef2f7;border-right:1px solid #eef2f7}
        .pc-list-scroll .mini-table th:last-child,.pc-list-scroll .mini-table td:last-child{border-right:0}
        .pc-list-scroll .mini-table thead{position:sticky;top:0;z-index:2}
        .pc-list-scroll .mini-table th:first-child,.pc-list-scroll .mini-table td:first-child{width:26px;text-align:center}
        .pc-list-scroll .mini-table th:last-child,.pc-list-scroll .mini-table td:last-child{width:34px;text-align:right}
        .pc-list-scroll .mini-table td>span{display:block;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .pc-list-scroll .mini-table tbody tr:last-child td{border-bottom:0}
        .pc-map-link{height:27px;padding:0 8px;border-radius:6px;display:inline-flex;align-items:center;justify-content:center;gap:4px;border:0;text-decoration:none;cursor:pointer;font-size:9px;font-weight:900;text-transform:uppercase;white-space:nowrap}
        .pc-map-link{background:#111;color:var(--yellow)}
        .pc-map-link:hover{background:#2a2a2a}
        .pc-map-link.sin-pc{background:var(--yellow);color:#111}
        .pc-map-link.sin-pc:hover{background:#ffcd39}
        .pc-user-name{font-weight:900;color:#111}
        .pc-status{display:inline-flex!important;align-items:center;justify-content:center;min-width:24px;height:16px;padding:0 5px;border-radius:999px;font-size:8px;font-weight:900;text-transform:uppercase;white-space:nowrap}
        .pc-status.yes{background:#dcfce7;color:#15803d}.pc-status.no{background:#fee2e2;color:#b91c1c}
        .pc-type-badge{display:inline-flex!important;align-items:center;justify-content:center;max-width:100%;height:16px;padding:0 5px;border-radius:999px;background:#f1f5f9;color:#334155;font-size:7px;font-weight:900;text-transform:uppercase;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .pc-review-badge{display:inline-flex!important;align-items:center;justify-content:center;max-width:100%;height:16px;padding:0 5px;border-radius:999px;font-size:7px;font-weight:900;text-transform:uppercase;white-space:nowrap}
        .pc-review-badge.sin-revisar{background:#eef2f7;color:#657086}.pc-review-badge.sin-cambio{background:#dcfce7;color:#15803d}.pc-review-badge.mantencion{background:#fff3cd;color:#a16207}.pc-review-badge.cambio{background:#fee2e2;color:#b91c1c}
        .pc-review-select{display:none;width:100%;height:21px;border:1px solid #f0b800;border-radius:5px;background:#fff8dc;color:#111;padding:0 4px;font-size:8px;font-weight:900;outline:none}
        /* La grilla de metricas queda con 3 datos, no 4. */
        .infra-section-pc .metric-row{grid-template-columns:repeat(3,minmax(0,1fr))}
        .infra-card.is-reviewing .pc-review-badge{display:none!important}
        .infra-card.is-reviewing .pc-review-select{display:block}
        .pc-type-select{display:none;width:100%;height:21px;border:1px solid #f0b800;border-radius:5px;background:#fff8dc;color:#111;padding:0 4px;font-size:8px;font-weight:900;outline:none;text-transform:uppercase}
        .infra-card.is-reviewing .pc-manual-type .pc-type-badge{display:none!important}
        .infra-card.is-reviewing .pc-manual-type .pc-type-select{display:block}
        .infra-card.is-reviewing .infra-inline-cancel{display:inline-flex}
        .infra-card.is-reviewing .infra-edit{height:26px;padding:0 9px;background:var(--yellow);color:#111;font-size:9px}
        .pc-review-form{margin:0}
        .pc-user-filter{position:relative;margin:0 0 7px}
        .pc-user-filter i{position:absolute;left:10px;top:50%;transform:translateY(-50%);color:#6d798d;font-size:10px;pointer-events:none}
        .pc-user-filter input{width:100%;height:30px;border:1px solid #d8dee8;border-radius:6px;background:#fff;padding:0 10px 0 29px;color:#111;font-size:10px;font-weight:900;outline:none}
        .pc-user-filter input:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(20,142,232,.12)}
        .pc-add-toggle{display:none;width:29px;height:29px;border:0;border-radius:6px;background:#111;color:var(--yellow);font-size:11px;align-items:center;justify-content:center;cursor:pointer}
        .infra-card.is-reviewing .pc-add-toggle{display:inline-flex}
        .pc-add-user{display:none;grid-template-columns:minmax(0,1fr) auto;gap:6px;margin-top:7px}
        .pc-add-user.is-open{display:grid}
        .pc-add-user input{width:100%;height:30px;border:1px solid #f0b800;border-radius:6px;background:#fff8dc;padding:0 9px;color:#111;font-size:10px;font-weight:900;outline:none}
        .pc-add-user button,.pc-remove-user{border:0;cursor:pointer;display:inline-flex;align-items:center;justify-content:center}
        .pc-add-user button{height:30px;border-radius:6px;background:#111;color:var(--yellow);font-size:10px}
        .pc-remove-user{display:none;width:20px;height:20px;border-radius:5px;background:#fee2e2;color:#dc2626;font-size:9px}
        .infra-card.is-reviewing .pc-remove-user{display:inline-flex}
        .pc-hidden-users{display:none;margin-top:8px;padding:8px 9px;border:1px dashed #cbd5e1;border-radius:7px;background:#f8fafc}
        .infra-card.is-reviewing .pc-hidden-users{display:block}
        .infra-card.is-reviewing .pc-hidden-users.vacio{display:none}
        .pc-hidden-title{margin:0 0 6px;color:#475569;font-size:8px;font-weight:900;text-transform:uppercase;letter-spacing:.4px}
        .pc-hidden-chips{display:flex;flex-wrap:wrap;gap:5px}
        .pc-hidden-chip{display:inline-flex;align-items:center;gap:6px;padding:3px 4px 3px 8px;border:1px solid #e2e8f0;border-radius:20px;background:#fff;color:#334155;font-size:10px;font-weight:900}
        .pc-hidden-chip button{border:0;cursor:pointer;display:inline-flex;align-items:center;gap:4px;padding:3px 8px;border-radius:20px;background:#111;color:var(--yellow);font-size:9px;font-weight:900}
        .pc-hidden-hint{margin:6px 0 0;color:#64748b;font-size:9px;font-weight:700}
        /* El lápiz al maestro de equipos aparece solo al pulsar Editar. */
        /* En negro, como el lápiz de impresión, para que se vea. */
        .pc-editar-link{display:none;width:20px;height:20px;border:0;padding:0;border-radius:5px;background:#111;color:var(--yellow);align-items:center;justify-content:center;text-decoration:none;font-size:9px;cursor:pointer}
        .pc-editar-link:hover{background:#000}
        /* Ventana del maestro de equipos encima de la vista de sucursal. */
        .ventana-equipo{position:fixed;inset:0;z-index:120;display:none;align-items:center;justify-content:center;background:rgba(15,23,42,.55);padding:24px}
        .ventana-equipo.abierta{display:flex}
        /* Alto definido: un iframe sin alto se queda en 150px y arrastra al
           formulario de adentro. */
        .ventana-equipo.ancha .ventana-equipo-caja{width:min(1080px,96vw)}
        .ventana-equipo-caja{display:flex;flex-direction:column;width:min(430px,96vw);height:min(88vh,760px);background:#fff;border-radius:12px;box-shadow:0 24px 60px rgba(15,23,42,.35);overflow:hidden}
        .ventana-equipo-head{display:flex;align-items:center;gap:9px;padding:11px 14px;background:#111;color:#fff}
        .ventana-equipo-head i{color:var(--yellow)}
        .ventana-equipo-head b{flex:1 1 auto;min-width:0;font-size:11px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .ventana-equipo-head button{width:26px;height:26px;border:0;border-radius:6px;background:#2b2b2b;color:#fff;font-size:12px;cursor:pointer;flex:0 0 auto}
        .ventana-equipo-head button:hover{background:var(--yellow);color:#111}
        .ventana-equipo iframe{flex:1 1 auto;min-height:0;width:100%;height:100%;border:0;background:#fff}
        /* Aviso mientras el maestro termina de cargar, para no dejar el recuadro en blanco. */
        .ventana-equipo-cargando{display:none;flex:1 1 auto;align-items:center;justify-content:center;gap:9px;background:#fff;color:#69788e;font-size:11px;font-weight:900;text-transform:uppercase;letter-spacing:.4px}
        .ventana-equipo.cargando .ventana-equipo-cargando{display:flex}
        .ventana-equipo.cargando iframe{display:none}
        .infra-card.is-reviewing .pc-editar-link{display:inline-flex}
        .pc-manual-name-input{width:100%;min-width:0;height:24px;border:1px solid #f0b800;border-radius:5px;background:#fff8dc;color:#111;padding:0 6px;font-size:10px;font-weight:900;outline:none}
        .action-wide{margin-top:13px;height:38px;border-radius:7px;background:#148ee8;color:#fff;text-decoration:none;font-size:12px;font-weight:900;text-transform:uppercase;display:flex;align-items:center;justify-content:center;gap:8px}
        .infra-count{margin-left:2px;min-width:24px;height:22px;border-radius:999px;background:#eef2f7;color:#111;display:inline-flex;align-items:center;justify-content:center;padding:0 7px;font-size:10px;font-weight:900}
        .resource-list{display:block}
        .resource-row{position:relative;padding:9px 0;border-bottom:1px solid #edf2f7;min-width:0}
        .resource-row:first-child{padding-top:1px}
        .resource-row:last-child{border-bottom:0;padding-bottom:1px}
        .resource-main{display:flex;align-items:center;justify-content:space-between;gap:10px;min-width:0}
        .resource-main b{font-size:12px;font-weight:900;color:#111;line-height:1.2;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .resource-main span{font-size:10px;font-weight:900;text-transform:uppercase;color:#5f6f86;flex:0 0 auto}
        .resource-meta{margin-top:4px;color:#607089;font-size:10px;font-weight:800;line-height:1.25;white-space:normal;overflow-wrap:anywhere}
        .resource-meta b{color:#111;font-weight:900}
        .resource-more{padding-top:8px;color:#5f6f86;font-size:10px;font-weight:900;text-transform:uppercase}
        .printer-list-scroll{max-height:178px;overflow-y:auto;overflow-x:hidden;scrollbar-gutter:stable;padding-right:5px}
        /* Las listas largas —los puntos de acceso— van completas dentro de una caja
           con scroll: se ven todas y se sabe dónde termina. */
        .lista-scroll-infra{max-height:216px;overflow-y:auto;overflow-x:hidden;scrollbar-gutter:stable;padding-right:4px}
        .lista-scroll-infra .item-table-head{position:sticky;top:0;z-index:2;background:#f8fafc}

        /* =========================================================
           LA GRILLA DE EQUIPOS DE RED
           La misma cara que el Inventario de Red: cabecera negra pegada arriba,
           una línea por equipo y un dato por celda.
           ========================================================= */
        .grilla-red-scroll{max-height:250px;overflow:auto;border:1px solid #e9edf2;border-radius:8px;scrollbar-gutter:stable}
        /* El mínimo está medido con los datos reales: "Punto de acceso" pide 111px y
           las MAC 121. La tarjeta es más angosta que la página del inventario, así
           que la caja scrollea de lado; el listado completo y ancho está allá. */
        .grilla-red{width:100%;min-width:1000px;border-collapse:collapse;table-layout:fixed;font-size:11.5px}
        .grilla-red thead{position:sticky;top:0;z-index:3}
        .grilla-red thead th{
            background:#111;color:#fff;height:28px;padding:3px 8px;font-size:9.5px;font-weight:900;
            text-transform:uppercase;letter-spacing:.3px;text-align:left;border:1px solid #2b2b2b;
            border-bottom:2px solid var(--yellow);white-space:nowrap;
        }
        .grilla-red thead th.col-n{width:3.4%}
        .grilla-red thead th:nth-child(2){width:22.5%}  /* Nombre */
        .grilla-red thead th:nth-child(3){width:11.5%}  /* Tipo */
        .grilla-red thead th:nth-child(4){width:16%}    /* Modelo */
        .grilla-red thead th:nth-child(5){width:9.5%}   /* IP */
        .grilla-red thead th:nth-child(6){width:12.5%}  /* Serie */
        .grilla-red thead th:nth-child(7){width:5.6%}   /* Versión */
        .grilla-red thead th:nth-child(8){width:19%}    /* Observaciones */
        .grilla-red tbody tr{background:#fff}
        .grilla-red tbody tr:nth-child(even){background:#fafbfc}
        .grilla-red tbody tr:hover td{background:#fff8e1}
        .grilla-red tbody td{
            height:26px;padding:2px 8px;border:1px solid #e9edf2;vertical-align:middle;
            font-size:11.5px;font-weight:700;color:#111;white-space:nowrap;overflow:hidden;
            text-overflow:ellipsis;line-height:1.2;
        }
        .grilla-red tbody td.col-n{text-align:right;color:#9aa3ad;background:#f4f6f8;padding:2px 6px}
        .grilla-red .mono-red{font-family:Consolas,monospace;font-weight:800;font-size:10.5px}
        .grilla-red .vacio-red{color:#c4cad1;font-weight:700}
        .grilla-red tbody tr.nivel-red-1 td.col-n{box-shadow:inset 3px 0 0 #38bdf8}
        .grilla-red tbody tr.nivel-red-2 td.col-n{box-shadow:inset 3px 0 0 var(--red)}
        .grilla-red tbody tr.nivel-red-3 td.col-n{box-shadow:inset 3px 0 0 var(--yellow)}
        .grilla-red tbody tr.nivel-red-4 td.col-n{box-shadow:inset 3px 0 0 var(--green)}
        .link-red-infra{font-family:Consolas,monospace;font-size:10.5px;font-weight:800;color:#0b5ed7;text-decoration:underline}
        .link-red-infra:hover{color:#0a58ca;background:#e7f0ff}
        .obs-extra-red{margin-left:6px;color:#6b7280;font-weight:700}
        .nota-red{margin:8px 0 0;font-size:10.5px;font-weight:800;color:#6b7280;line-height:1.5}
        .nota-red a{color:#0b5ed7}
        .printer-title{display:block!important;flex:1 1 auto;min-width:0;white-space:normal!important;overflow:visible!important;text-overflow:clip!important;line-height:1.3}
        .printer-title .printer-model,.printer-title .printer-location,.printer-title .printer-separator{display:inline!important;color:#111!important;font-size:11px!important;font-weight:900!important;text-transform:none!important;white-space:normal!important;overflow:visible!important;text-overflow:clip!important}
        .empty-compact{min-height:58px;display:flex;align-items:center;justify-content:center;color:#78869a;font-size:11px;font-weight:900;text-align:center}
        .aux-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;margin-top:10px;padding-top:10px;border-top:1px solid #edf2f7}
        .aux-grid.single{grid-template-columns:1fr}
        .aux-item{min-width:0}
        .aux-item span{display:block;color:#69788e;font-size:9px;font-weight:900;text-transform:uppercase;margin-bottom:3px}
        .aux-item b{display:block;color:#111;font-size:11px;font-weight:900;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .card-bullets{margin:5px 0 0;padding-left:16px}
        .card-bullets li{color:#28364c;font-size:11px;font-weight:800;line-height:1.35;margin-bottom:3px;overflow-wrap:anywhere}
        .card-empty-line{margin:5px 0 0;color:#8490a2;font-size:11px;font-weight:800;font-style:italic}
        .card-requirement{margin-top:9px;padding-top:8px;border-top:1px solid #e6ebf2;min-width:0}
        .card-requirement-label{display:block;margin-bottom:3px;color:#a31c27;font-size:8px;font-weight:900;text-transform:uppercase}
        .card-requirement-text{display:block;color:#28364c;font-size:10px;font-weight:800;line-height:1.35;white-space:normal;overflow-wrap:anywhere}
        .card-requirement-text.is-empty{color:#8490a2;font-style:italic}
        .pc-report-edit-fields{display:none;grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;margin-top:8px;padding-top:8px;border-top:1px solid #e6ebf2}
        .pc-report-edit-fields label{display:flex;min-width:0;flex-direction:column;gap:4px;color:#334155;font-size:8px;font-weight:900;text-transform:uppercase}
        .pc-report-editor{width:100%;min-height:50px;resize:vertical;border:1px solid #f0b800;border-radius:6px;background:#fff8dc;padding:7px 8px;color:#111;font-family:inherit;font-size:10px;font-weight:800;line-height:1.35;text-transform:none;outline:none}
        .pc-requirement-editor{display:none;min-height:46px}
        .infra-card.is-reviewing .pc-report-edit-fields{display:grid}
        .infra-card.is-reviewing .pc-requirement-display{display:none}
        .infra-card.is-reviewing .pc-requirement-editor{display:block}
        .infra-card.is-editing .card-requirement-label{color:#8b6510}
        .note{margin-top:12px;border-radius:9px;padding:9px 11px;background:#f3edff;color:#641fc5;font-size:11px;font-weight:900;display:flex;align-items:center;gap:9px}
        .infra-inline-cancel{display:none;width:auto;height:29px;padding:0 8px;align-items:center;justify-content:center;gap:4px;border:0;border-radius:6px;background:#f1f3f6;color:#dc3545;cursor:pointer;flex:0 0 auto;font-size:9px;font-weight:900;text-transform:uppercase}
        .infra-card.is-editing .infra-inline-cancel{display:inline-flex}
        .infra-card.is-editing .infra-edit{height:26px;padding:0 9px;background:var(--yellow);color:#111;font-size:9px}
        .infra-card.is-editing .infra-head{padding-top:9px;padding-bottom:9px}
        .infra-card.is-editing .infra-count{display:none}
        /* El formulario solo transporta datos ocultos, salvo cuando lleva la
           planilla editable dentro de la tarjeta. */
        .infra-inline-form{display:none!important}
        .infra-card.is-editing .infra-inline-form:has(.infra-planilla){display:block!important}
        .infra-inline-fields{display:block}
        .infra-inline-add{display:none;width:auto;height:29px;padding:0 8px;align-items:center;justify-content:center;gap:4px;border:0;border-radius:6px;background:#111;color:var(--yellow);font-size:9px;font-weight:900;text-transform:uppercase;cursor:pointer;flex:0 0 auto}
        .infra-card.is-editing .infra-inline-add{display:inline-flex}
        .inline-delete-row{display:none;position:absolute;right:0;top:50%;transform:translateY(-50%);width:24px;height:24px;align-items:center;justify-content:center;border:0;border-radius:6px;background:#fee2e2;color:#dc2626;font-size:9px;cursor:pointer}
        .infra-card.is-editing .inline-delete-row{display:inline-flex}
        .infra-card.is-editing .resource-row{padding-right:30px}
        .resource-extra{display:none}
        .infra-card.is-editing .resource-extra{display:block}
        .infra-card.is-editing .resource-more{display:none}
        [data-inline-field]{outline:none}
        .infra-card.is-editing [data-inline-field]{cursor:text;background:#fff8dc;box-shadow:inset 0 -1px 0 var(--yellow);border-radius:3px;padding-left:2px;padding-right:2px}
        .infra-section-internet .infra-body{padding-top:9px;padding-bottom:11px}
        .internet-links{display:grid;gap:0}
        .internet-table-head,.internet-row{display:grid;grid-template-columns:1.1fr .8fr 1fr .9fr .9fr;gap:10px;align-items:center;min-width:0}
        .internet-table-head{padding:0 30px 4px 0;border-bottom:1px solid #edf2f7;color:#5f6f86;font-size:8px;font-weight:900;text-transform:uppercase}
        .internet-row{padding:7px 30px 7px 0}
        .internet-summary{display:contents}
        .internet-name,.internet-kind-field,.internet-field{min-width:0}
        .internet-name{order:1}.internet-kind-field{order:2}.internet-detail-grid .internet-field:nth-child(1){order:3}.internet-detail-grid .internet-field:nth-child(2){order:4}.internet-detail-grid .internet-field:nth-child(3){order:5}
        .internet-name>span,.internet-kind-field>span,.internet-field>span{display:none}
        .internet-name b,.internet-kind-field b,.internet-field b{display:block;color:#111;font-size:11px;font-weight:900;line-height:1.25;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .internet-kind-field b{text-align:left;text-transform:uppercase;color:#5f6f86}
        .internet-detail-grid{display:contents}
        .puntos-detalle{margin-top:8px;padding-top:7px;border-top:1px solid #edf2f7}
        /* Los listados de la tarjeta se ven como la planilla del maestro. */
        .infra-sub-title{display:block;margin:0 0 4px;color:#111;font-size:9px;font-weight:900;text-transform:uppercase;letter-spacing:.4px}
        .item-list{border:1px solid #e2e8f0;border-radius:7px;overflow:hidden}
        .item-table-head,.item-row{display:grid;gap:10px;align-items:center;min-width:0}
        .item-table-head{padding:4px 8px;background:#eef2f7;border-bottom:1px solid #e2e8f0;color:#334155;font-size:8px;font-weight:900;text-transform:uppercase}
        .item-row{padding:5px 8px;border-bottom:1px solid #f1f5f9}
        .item-row:last-child{border-bottom:0}
        .item-list .empty-compact{min-height:40px}
        .item-list .resource-more{padding:4px 8px;border-top:1px solid #f1f5f9}
        /* Inventario de equipos: presencia y aviso de lo no encontrado. */
        .pc-equipo-nombre{display:block;color:#111;font-size:10px;font-weight:900}
        .pc-list-scroll .pc-user-name{font-size:10px;font-weight:800;color:#334155}
        .pc-user-name.pc-sin-usuario{color:#b45309}
        /* Las filas que ocupan todo el ancho (el separador y los avisos) se leen
           desde la izquierda, no alineadas como la última columna. */
        .pc-list-scroll .mini-table td[colspan]{text-align:left}
        .pc-separador td{padding:5px 6px!important;background:#eef2f7;color:#334155;font-size:8px;font-weight:900;text-transform:uppercase;letter-spacing:.4px;border-bottom:1px solid #dde4ee}
        .pc-presente{display:none;align-items:center;justify-content:center}
        .pc-presente input{width:15px;height:15px;accent-color:#16a34a;cursor:pointer}
        .infra-card.is-reviewing .pc-presente{display:inline-flex}
        /* !important porque .pc-status ya trae display con !important. */
        .infra-card.is-reviewing [data-pc-presencia]{display:none!important}
        tr.pc-no-encontrado .pc-user-name{color:#b91c1c}
        tr.pc-no-encontrado .pc-equipo-nombre{color:#dc6b6b}
        tr.pc-no-encontrado{background:#fef4f4}
        /* Clave de cámara: se muestra tal cual, igual que en el maestro. */
        .cam-clave{display:block;min-width:0;color:#111;font-size:11px;font-weight:900;letter-spacing:.2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .infra-section-camaras .printer-edit-link{margin-left:0;width:22px;height:22px;font-size:9px}
        .printer-edit-link{margin-left:8px;width:24px;height:24px;border:0;padding:0;border-radius:6px;background:#111;color:var(--yellow);display:inline-flex;align-items:center;justify-content:center;font-size:10px;text-decoration:none;flex:0 0 auto;cursor:pointer}
        .printer-edit-link:hover{background:#000}
        .item-field{min-width:0}
        .item-field>span{display:none}
        .item-field>b{display:block;color:#111;font-size:11px;font-weight:900;line-height:1.25;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .item-field>b.vacio{color:#98a4b5;font-weight:700}
        .network-report-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;margin-top:7px;padding-top:7px;border-top:1px solid #edf2f7}
        .network-metric{display:flex;flex-direction:column;gap:3px;min-width:0}
        .network-metric>span{color:#69788e;font-size:8px;font-weight:900;text-transform:uppercase;line-height:1.2}
        .network-metric>b{display:block;color:#111;font-size:13px;font-weight:900;line-height:1.25;white-space:normal;overflow-wrap:anywhere}
        .infra-section-internet.is-editing .internet-row{padding-right:30px}
        .infra-section-internet.is-editing .internet-name b[data-inline-field],.infra-section-internet.is-editing .internet-kind-field b[data-inline-field],.infra-section-internet.is-editing .internet-field b[data-inline-field],.infra-section-internet.is-editing .network-metric b[data-inline-field]{display:block;min-height:24px;border:1px solid #f0b800;background:#fff8dc;box-shadow:none;border-radius:6px;padding:6px 7px!important;line-height:1.2;text-align:left;white-space:normal;overflow:visible;text-overflow:clip}
        .infra-section-internet.is-editing .card-requirement-text[data-inline-field]{display:block;width:100%;min-height:52px;border:1px solid #f0b800;background:#fff8dc;box-shadow:none;border-radius:6px;padding:8px!important;white-space:pre-wrap}
        .infra-section-internet .card-requirement{margin-top:7px;padding-top:7px}
        .infra-section-internet .card-requirement-text{font-size:9px;line-height:1.25}
        .infra-section-internet.is-editing .internet-links [data-inline-field]{cursor:text;white-space:normal;overflow:visible;text-overflow:clip}
        .infra-section-internet.is-editing .internet-row{align-items:stretch}
        .infra-section-internet.is-editing .internet-table-head{display:none}
        .infra-section-internet.is-editing .internet-name>span,.infra-section-internet.is-editing .internet-kind-field>span,.infra-section-internet.is-editing .internet-field>span{display:block;margin-bottom:3px;color:#5f6f86;font-size:8px;font-weight:900;text-transform:uppercase}
        .internet-layer-shell{display:grid;grid-template-columns:minmax(0,1fr);gap:8px;align-items:start}
        .infra-section-internet.is-adding-internet .internet-layer-shell{grid-template-columns:minmax(0,1fr)}
        .internet-add-panel{display:none;border:1px solid #dfe5ef;border-radius:7px;background:#fff;box-shadow:0 10px 22px rgba(15,23,42,.08);padding:8px;min-width:0;order:-1}
        .infra-section-internet.is-adding-internet .internet-add-panel{display:block}
        .internet-add-head{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:5px}
        .internet-add-head b{font-size:10px;font-weight:900;text-transform:uppercase;color:#111}
        .internet-add-close{width:24px;height:24px;border:0;border-radius:6px;background:#f1f3f6;color:#dc3545;font-size:10px;cursor:pointer}
        .internet-add-grid{display:grid;grid-template-columns:1.05fr 1fr .85fr .8fr .85fr 112px;gap:7px;align-items:end}
        .internet-add-save{height:31px}
        .internet-add-field{display:flex;flex-direction:column;gap:3px;min-width:0}
        .internet-add-field span{color:#5f6f86;font-size:8px;font-weight:900;text-transform:uppercase}
        .internet-add-field input,.internet-add-field select{width:100%;height:31px;border:1px solid #f0b800;border-radius:6px;background:#fff8dc;color:#111;padding:0 7px;font-size:10px;font-weight:900;outline:none}
        .internet-add-save{border:0;border-radius:6px;background:var(--yellow);color:#111;font-size:9px;font-weight:900;text-transform:uppercase;cursor:pointer}
        @media(max-width:1180px){.internet-add-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.internet-add-save{grid-column:1/-1}}
        .resource-meta .meta-part{display:inline}
        .resource-meta .meta-part+.meta-part:before{content:' · ';color:#94a0b2}
        .infra-fixed-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:7px;margin-bottom:9px}
        .infra-section-internet .infra-fixed-grid{grid-template-columns:repeat(3,minmax(0,1fr))}
        .infra-section-wifi .infra-fixed-grid{grid-template-columns:1fr}
        .infra-field{display:flex;flex-direction:column;gap:6px}
        .infra-field.full{grid-column:1/-1}
        .infra-field>span{font-size:9px;font-weight:900;text-transform:uppercase;color:#334155}
        .infra-field input,.infra-field select{width:100%;min-width:0;height:34px;border:1px solid #cfd6e2;border-radius:6px;padding:0 8px;font-size:10px;font-weight:900;outline:none;background:#fff}
        .infra-field input:focus,.infra-field select:focus{border-color:var(--yellow);box-shadow:0 0 0 3px rgba(255,193,7,.18)}
        .infra-inline-form .infra-field{position:relative;gap:0}
        .infra-inline-form .infra-field>span{display:block;position:absolute;left:7px;top:3px;z-index:1;color:#69788e;font-size:7px;line-height:1;font-weight:900;pointer-events:none}
        .infra-inline-form .infra-field input{padding:9px 7px 0}
        .collection-head{display:flex;align-items:center;justify-content:space-between;gap:10px;margin:0 0 4px;padding-top:8px;border-top:1px solid #e7ebf1}
        .collection-head b{font-size:10px;font-weight:900;text-transform:uppercase;color:#111}
        .collection-add{width:28px;height:27px;padding:0;border:0;border-radius:6px;background:#111;color:var(--yellow);font-size:10px;font-weight:900;cursor:pointer}
        .collection-empty{padding:12px 8px;border:1px dashed #cfd6e2;border-radius:6px;color:#748196;text-align:center;font-size:9px;font-weight:900}
        .collection-item{position:relative;padding:5px 31px 5px 0;border-top:1px solid #e7ebf1}
        .collection-item:first-child{border-top:0}
        .collection-item-head{position:absolute;right:0;top:5px;z-index:2;margin:0}
        .collection-item-head b{display:none}
        .collection-remove{width:25px;height:25px;border:0;border-radius:6px;background:#fee2e2;color:#dc2626;font-size:9px;cursor:pointer}
        .collection-fields{display:grid;grid-template-columns:repeat(12,minmax(0,1fr));gap:5px}
        .collection-fields .infra-field{grid-column:span 6;gap:0}
        .collection-fields .infra-field input{height:34px;padding:9px 7px 0;font-size:9px}
        .collection-fields.fields-4 .infra-field{grid-column:span 6}
        .collection-fields.fields-5 .infra-field:nth-child(-n+2){grid-column:span 6}
        .collection-fields.fields-5 .infra-field:nth-child(n+3){grid-column:span 4}
        .collection-fields.fields-6 .infra-field{grid-column:span 4}
        .collection-fields.fields-7 .infra-field:nth-child(-n+3){grid-column:span 4}
        .collection-fields.fields-7 .infra-field:nth-child(n+4){grid-column:span 3}
        .report-prep{margin-top:16px;background:#fff;border:1px solid #c4cddd;border-top:4px solid #23456f;border-radius:8px;box-shadow:0 4px 14px rgba(7,19,39,.10);overflow:hidden}
        .report-prep-head{min-height:62px;padding:10px 18px;display:flex;align-items:center;gap:11px;border-bottom:1px solid #e8edf4}
        .report-prep-head>i{font-size:21px;color:#23456f}
        .report-prep-title{min-width:0}
        .report-prep-title h2{margin:0;color:#111;font-size:16px;font-weight:900;text-transform:uppercase}
        .report-prep-title p{margin:3px 0 0;color:#637189;font-size:10px;font-weight:800}
        .report-prep-actions{margin-left:auto;display:flex;align-items:center;gap:7px}
        .report-prep-btn{height:34px;padding:0 12px;border:0;border-radius:7px;display:inline-flex;align-items:center;justify-content:center;gap:6px;background:#111;color:var(--yellow);font-size:10px;font-weight:900;text-transform:uppercase;text-decoration:none;cursor:pointer}
        .report-prep-btn.secondary{background:#eef2f7;color:#1f3555}
        .report-saved{margin:12px 18px 0;padding:10px 12px;border-left:4px solid #16a34a;background:#ecfdf3;color:#08772a;font-size:11px;font-weight:900}
        .report-prep-form{display:none;padding:18px}
        .report-prep.is-open .report-prep-form{display:block}
        .report-form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:15px}
        .report-form-section{min-width:0;padding-top:10px;border-top:2px solid #d8e2ef}
        .report-form-section.full{grid-column:1/-1}
        .report-form-section h3{margin:0 0 10px;color:#23456f;font-size:12px;font-weight:900;text-transform:uppercase}
        .report-field-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}
        .report-field{display:flex;min-width:0;flex-direction:column;gap:5px}
        .report-field.full{grid-column:1/-1}
        .report-field label{color:#334155;font-size:9px;font-weight:900;text-transform:uppercase}
        .report-field input,.report-field textarea{width:100%;border:1px solid #cfd7e3;border-radius:6px;background:#fff;color:#111;padding:8px;font:800 11px Arial,sans-serif;outline:none;resize:vertical}
        .report-field input{height:36px}.report-field textarea{min-height:62px;line-height:1.35}
        .report-field input:focus,.report-field textarea:focus{border-color:var(--yellow);box-shadow:0 0 0 3px rgba(255,193,7,.17)}
        .report-form-note{margin:0 0 12px;padding:9px 11px;background:#eef6ff;border-left:3px solid #2374bf;color:#36506f;font-size:10px;font-weight:800;line-height:1.35}
        .report-form-actions{display:flex;align-items:center;justify-content:flex-end;gap:8px;margin-top:15px;padding-top:13px;border-top:1px solid #e6ebf2}
        .report-form-actions button{height:36px;padding:0 15px;border:0;border-radius:7px;font-size:10px;font-weight:900;text-transform:uppercase;cursor:pointer}
        .report-form-actions .save{background:var(--yellow);color:#111}.report-form-actions .cancel{background:#eef2f7;color:#40506a}
        @media(max-width:1280px){.infra-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.branch-topbar{height:auto;min-height:96px;align-items:flex-start;flex-direction:column;padding:20px 24px}.branch-tools{width:100%}.branch-search{width:100%;flex:1 1 auto}.page-content{height:calc(100vh - 136px);padding:22px}}
        @media(max-width:760px){body{overflow:auto}.main-content{height:auto;min-height:100vh}.page-content{height:auto}.branch-tools{align-items:stretch;flex-direction:column}.infra-grid{grid-template-columns:1fr}.metric-row{grid-template-columns:repeat(2,1fr)}.infra-fixed-grid{grid-template-columns:1fr}.collection-fields .infra-field{grid-column:span 6!important}.report-prep-head{align-items:flex-start;flex-wrap:wrap}.report-prep-actions{width:100%;margin-left:0}.report-prep-btn{flex:1}.report-form-grid,.report-field-grid{grid-template-columns:1fr}.report-form-section.full,.report-field.full{grid-column:auto}}
    </style>
</head>
<body>
<?php include 'sidebar.php'; ?>

<div class="main-content">
    <header class="branch-topbar">
        <div class="branch-title">
            <h1>Vista sucursal</h1>
            <p>Resumen rápido de activos, red e infraestructura TI por sucursal.</p>
        </div>
        <div class="branch-tools">
            <div class="branch-search" data-branch-search>
                <i class="fas fa-search"></i>
                <input type="text" id="branchSearchTop" placeholder="Buscar por sucursal..." autocomplete="off" value="<?= h($nombreSucursal) ?>">
                <div class="branch-results"></div>
            </div>
        </div>
    </header>

    <main class="page-content">
        <?php if (!$sucursalActual): ?>
            <section class="empty-state">
                <div class="empty-card">
                    <div class="empty-icon"><i class="fas fa-building"></i></div>
                    <h2>Selecciona una sucursal</h2>
                    <p>Busca una sucursal para revisar usuarios, equipos, impresoras, enlaces, cámaras y red registrada.</p>
                    <div class="branch-search" data-branch-search>
                        <i class="fas fa-search"></i>
                        <input type="text" id="branchSearchBig" placeholder="Ej: Salamanca, Antofagasta, Casa Matriz..." autocomplete="off" autofocus>
                        <div class="branch-results"></div>
                    </div>
                </div>
            </section>
        <?php else: ?>
            <section class="infra-grid">
                <article class="infra-card infra-section-datos">
                    <div class="infra-head">
                        <i class="fas fa-building-columns"></i><h2>Datos de la sucursal</h2>
                        <?php if ($puedeEditarInfra): ?>
                            <div class="infra-actions">
                                <button type="button" class="infra-edit" onclick="editarTarjetaInfra(this, 'datos')"><i class="fas fa-pen"></i><span>Editar</span></button>
                                <button type="button" class="infra-inline-cancel" onclick="cancelarTarjetaInfra(this)" title="Cancelar cambios" aria-label="Cancelar cambios"><i class="fas fa-xmark"></i><span>Cancelar</span></button>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="infra-body">
                        <div class="kv"><span>Sucursal:</span><b><?= h($nombreSucursal) ?></b></div>
                        <div class="kv"><span>Zona:</span><b><?= h(datoInfra($zonaSucursal, 'Sin zona')) ?></b></div>
                        <div class="kv"><span>Encargado:</span><b data-inline-field="encargado" data-inline-raw="<?= h(rawItemInfra($datosEncargado)) ?>"><?= h($datosEncargado) ?></b></div>
                        <div class="kv"><span>Estado:</span><b data-inline-field="estado" data-inline-raw="<?= h(rawItemInfra($datosEstado)) ?>" class="<?= normalizarSucursalInfra($datosEstado) === 'activo' ? 'ok' : 'warn' ?>"><?= h($datosEstado) ?></b></div>
                        <div class="kv"><span>Dirección:</span><b data-inline-field="direccion" data-inline-raw="<?= h(rawItemInfra($datosDireccion)) ?>"><?= h($datosDireccion) ?></b></div>
                        <div class="kv"><span>Últ. revisión:</span><b data-inline-field="ultima_revision" data-inline-raw="<?= h(rawItemInfra($datosRevision)) ?>"><?= h($datosRevision) ?></b></div>
                        <?php if ($puedeEditarInfra) renderEditorInfraInline('datos', $nombreSucursal); ?>
                    </div>
                </article>

                <?php /* Esta tarjeta se usa siempre para marcar el inventario, así que
                         viene editable desde el principio: no hay botón "Editar". */ ?>
                <article class="infra-card blue infra-section-pc<?= $puedeEditarInfra ? ' is-reviewing' : '' ?>">
                    <div class="infra-head">
                        <i class="fas fa-desktop"></i><h2>PC / Equipos</h2><span class="infra-count" data-pc-user-total-label><?= (int)$pcTotalInventarioInfra ?> PC</span>
                        <?php /* Nada que guardar acá: el PC se corrige en su maestro
                                 con el lápiz de cada fila. */ ?>
                        <?php if (!$puedeEditarInfra): ?>
                            <a class="infra-edit" href="usuarios.php?buscar=<?= rawurlencode($nombreSucursal) ?>"><i class="fas fa-users"></i> Ver</a>
                        <?php endif; ?>
                    </div>
                    <div class="infra-body">
                        <div class="metric-row">
                            <div class="mini-metric"><span>Total PC:</span><b><?= (int)$pcTotalInventarioInfra ?></b></div>
                            <div class="mini-metric"><span>En uso:</span><b class="ok"><?= (int)$pcEnUsoInfra ?></b></div>
                            <div class="mini-metric"><span>Sobrando:</span><b class="<?= $pcSobrandoInfra > 0 ? 'warn' : '' ?>"><?= (int)$pcSobrandoInfra ?></b></div>
                            <?php /* "No encontrados" salía de las marcas de presencia, que ya no se piden. */ ?>
                        </div>
                        <form class="pc-review-form" method="POST" action="sucursales_infra.php" data-pc-review-form>
                            <input type="hidden" name="action" value="save_sucursal_pc_revision">
                            <input type="hidden" name="sucursal" value="<?= h($nombreSucursal) ?>">
                            <input type="hidden" name="pc_total_notebook" data-pc-sum="total_notebook" value="<?= (int)$pcTotalNotebookInfra ?>">
                            <input type="hidden" name="pc_total_computador" data-pc-sum="total_computador" value="<?= (int)$pcTotalComputadorInfra ?>">
                            <input type="hidden" name="pc_renovar_notebook" data-pc-sum="renovar_notebook" value="<?= (int)$pcRenovarNotebookInfra ?>">
                            <input type="hidden" name="pc_renovar_computador" data-pc-sum="renovar_computador" value="<?= (int)$pcRenovarComputadorInfra ?>">
                            <div class="pc-user-filter">
                                <i class="fas fa-search"></i>
                                <input type="search" placeholder="Buscar PC o usuario..." autocomplete="off" aria-label="Buscar PC de la sucursal" oninput="filtrarUsuariosSucursal(this)">
                            </div>
                            <div class="pc-list-scroll">
                            <table class="mini-table">
                                <thead><tr><th>#</th><th>Equipo</th><th>Usuario</th><th aria-label="Acci&oacute;n"></th></tr></thead>
                                <tbody>
                                <?php foreach ($inventarioPcInfra as $idx => $filaPcInv): ?>
                                    <?php
                                    $equipoPc = $filaPcInv['equipo'];
                                    $usuarioPc = $filaPcInv['usuario'] ?? [];
                                    $idEquipoPc = $equipoPc ? (string)($equipoPc['id'] ?? '') : '';
                                    $presentePc = $idEquipoPc !== '' && isset($equiposPresentesInfra[$idEquipoPc]);
                                    $rutPc = trim((string)($usuarioPc['rut'] ?? ''));
                                    $tienePc = $equipoPc ? true : !empty($usuarioPc['_pc_asignado']);
                                    $esManualPc = !empty($usuarioPc['_pc_manual']);
                                    $extraIdPc = $usuarioPc['_pc_extra_id'] ?? '';
                                    $revisionPc = $usuarioPc['_pc_revision'] ?? 'sin_revisar';
                                    $tipoPc = $equipoPc ? clasificarEquipoInfra($equipoPc) : trim((string)($usuarioPc['_pc_tipo_sistema'] ?? ''));
                                    $tipoPcLabel = $tipoPc === 'notebook' ? 'Notebook' : ($tipoPc === 'computador' ? 'PC' : datoInfra($tipoPc, 'N/A'));
                                    $nombreEquipoPc = $equipoPc ? trim((string)($equipoPc['nombre_equipo'] ?? '')) : '';
                                    /* El usuario que se muestra es el que tiene asignado el equipo, aunque
                                       no calce con la lista de usuarios activos de la sucursal. */
                                    $nombreUsuarioPc = trim((string)($usuarioPc['nombre'] ?? ''));
                                    if ($nombreUsuarioPc === '' && $equipoPc) $nombreUsuarioPc = trim((string)($equipoPc['usuario_asignado'] ?? ''));
                                    $sinUsuarioPc = $equipoPc && $nombreUsuarioPc === '';
                                    /* Si la persona asignada está bloqueada, el equipo quedó liberado. */
                                    $liberadoPc = false;
                                    if ($equipoPc) {
                                        $keyAsignadoPc = normalizarSucursalInfra($equipoPc['usuario_asignado'] ?? '');
                                        $liberadoPc = $keyAsignadoPc !== '' && isset($bloqueadosPorNombreInfra[$keyAsignadoPc]);
                                    }
                                    $soloInventarioPc = $equipoPc && $rutPc === '';
                                    ?>
                                    <?php if ($idx === $primerSoloInfra && $primerSoloInfra > 0 && count($inventarioPcInfra) > $primerSoloInfra): ?>
                                        <tr class="pc-separador" data-pc-separador>
                                            <td colspan="4">PC sin usuario (<?= count($inventarioPcInfra) - $primerSoloInfra ?>)</td>
                                        </tr>
                                    <?php endif; ?>
                                    <tr data-pc-user-row
                                        data-inventario="<?= $soloInventarioPc ? '1' : '0' ?>"
                                        data-search="<?= h($nombreUsuarioPc . ' ' . $rutPc . ' ' . ($usuarioPc['cargo'] ?? '') . ' ' . $nombreEquipoPc . ' ' . ($equipoPc['numero_serie'] ?? '') . ' ' . $tipoPcLabel) ?>"
                                        data-manual="<?= $esManualPc ? '1' : '0' ?>"
                                        class="<?= ($equipoPc && !$presentePc && $inventarioHechoInfra) ? 'pc-no-encontrado' : '' ?>">
                                        <td><?= $idx + 1 ?></td>
                                        <?php /* Una columna por dato para que la fila sea de una sola línea:
                                                 el equipo manda y el usuario va al lado. */ ?>
                                        <td>
                                            <span class="pc-equipo-nombre" title="<?= h($nombreEquipoPc) ?>"><?= h($nombreEquipoPc !== '' ? $nombreEquipoPc : '—') ?></span>
                                        </td>
                                        <td>
                                            <span class="pc-user-name<?= ($sinUsuarioPc || $liberadoPc) ? ' pc-sin-usuario' : '' ?>" title="<?= h($nombreUsuarioPc) ?>"><?= h($nombreUsuarioPc !== '' ? $nombreUsuarioPc : 'Sin usuario') ?></span>
                                            <?php if ($esManualPc): ?>
                                                <input type="hidden" name="pc_extra_id[]" value="<?= h($extraIdPc) ?>">
                                                <input type="hidden" name="pc_extra_nombre[]" value="<?= h($usuarioPc['nombre'] ?? '') ?>">
                                                <input type="hidden" name="pc_extra_cargo[]" value="<?= h($usuarioPc['cargo'] ?? '') ?>">
                                            <?php endif; ?>
                                        </td>
                                        <?php /* Presente, Tipo y Revisión se sacaron: el PC se
                                                 corrige en su maestro con el lápiz. */ ?>
                                        <td>
                                            <?php if ($equipoPc && trim((string)($equipoPc['mac'] ?? '')) !== ''): ?>
                                                <?php /* Se edita en una ventana encima, sin salir de la sucursal. */ ?>
                                                <button type="button" class="pc-editar-link"
                                                        onclick="abrirVentanaEquipo(<?= h(json_encode(trim((string)$equipoPc['mac']), JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>, <?= h(json_encode(trim((string)($equipoPc['nombre_equipo'] ?? '')) ?: 'este PC', JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>)"
                                                        title="Editar este PC sin salir de la sucursal"
                                                        aria-label="Editar este PC"><i class="fas fa-pen"></i></button>
                                            <?php endif; ?>
                                            <?php /* Solo el lápiz: el PC se corrige en su maestro. */ ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if (!$inventarioPcInfra): ?>
                                    <tr data-pc-empty-state><td colspan="4" class="muted">
                                        <?php if ($equiposFueraInfra): ?>
                                            Los <?= count($equiposFueraInfra) ?> equipos de esta sucursal est&aacute;n sacados del listado. Pulsa <b>Editar</b> para restaurarlos.
                                        <?php else: ?>
                                            Sin equipos registrados en esta sucursal.
                                        <?php endif; ?>
                                    </td></tr>
                                <?php endif; ?>
                                <tr data-pc-search-empty style="display:none"><td colspan="4" class="muted">No se encontraron equipos.</td></tr>
                                </tbody>
                            </table>
                            </div>
                            <?php if ($puedeEditarInfra): ?>
                                <?php /* Se reenv&iacute;an los que ya estaban ocultos: si no, volver&iacute;an solos al guardar. */ ?>
                                <div data-pc-exclusions>
                                    <?php foreach ($usuariosPcOcultosInfra as $ocultoPc): ?>
                                        <input type="hidden" name="pc_excluir[]" value="<?= h(trim((string)($ocultoPc['rut'] ?? ''))) ?>">
                                    <?php endforeach; ?>
                                    <?php foreach ($equiposFueraInfra as $equipoFuera): ?>
                                        <input type="hidden" name="equipo_excluir[]" value="<?= h((string)($equipoFuera['id'] ?? '')) ?>">
                                    <?php endforeach; ?>
                                </div>
                                <div class="pc-hidden-users<?= ($usuariosPcOcultosInfra || $equiposFueraInfra) ? '' : ' vacio' ?>" data-pc-hidden-users>
                                    <p class="pc-hidden-title">
                                        <i class="fas fa-eye-slash"></i>
                                        Sacados del listado (<span data-pc-hidden-count><?= count($usuariosPcOcultosInfra) + count($equiposFueraInfra) ?></span>)
                                    </p>
                                    <div class="pc-hidden-chips" data-pc-hidden-chips>
                                        <?php foreach ($usuariosPcOcultosInfra as $ocultoPc): ?>
                                            <span class="pc-hidden-chip" data-pc-hidden-rut="<?= h(trim((string)($ocultoPc['rut'] ?? ''))) ?>">
                                                <span><?= h(datoInfra($ocultoPc['nombre'] ?? '', 'Sin nombre')) ?></span>
                                                <button type="button" onclick="restaurarUsuarioPcOculto(this)" title="Volver a mostrar en el listado"><i class="fas fa-rotate-left"></i> Restaurar</button>
                                            </span>
                                        <?php endforeach; ?>
                                        <?php foreach ($equiposFueraInfra as $equipoFuera): ?>
                                            <span class="pc-hidden-chip" data-pc-hidden-equipo="<?= h((string)($equipoFuera['id'] ?? '')) ?>">
                                                <span><?= h(datoInfra($equipoFuera['nombre_equipo'] ?? '', 'Equipo')) ?></span>
                                                <button type="button" onclick="restaurarEquipoPcOculto(this)" title="Volver a mostrar en el listado"><i class="fas fa-rotate-left"></i> Restaurar</button>
                                            </span>
                                        <?php endforeach; ?>
                                    </div>
                                    <p class="pc-hidden-hint">Vuelven al listado cuando guardes.</p>
                                </div>
                            <?php endif; ?>
                        </form>
                    </div>
                </article>

                <article class="infra-card red infra-section-internet">
                    <div class="infra-head">
                        <i class="fas fa-wifi"></i><h2>Internet</h2><span class="infra-count"><?= count($internetItems) ?></span>
                        <?php if ($puedeEditarInfra): ?>
                            <div class="infra-actions">
                                <button type="button" class="infra-edit" onclick="editarPlanillaInfra(this, 'internet')"><i class="fas fa-plus"></i><span>Agregar</span></button>
                                <button type="button" class="infra-inline-cancel" onclick="cancelarTarjetaInfra(this)" title="Cancelar cambios" aria-label="Cancelar cambios"><i class="fas fa-xmark"></i><span>Cancelar</span></button>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="infra-body">
                        <?php if ($puedeEditarInfra) renderEditorInfraInline('internet', $nombreSucursal); ?>
                        <div class="internet-layer-shell">
                        <div class="resource-list internet-links" data-resource-list>
                            <?php if ($internetItems): ?>
                                <div class="internet-table-head" aria-hidden="true">
                                    <span>Enlace</span><span>Tipo</span><span>Proveedor</span><span>Velocidad</span><span>Costo</span>
                                </div>
                            <?php endif; ?>
                            <?php foreach ($internetItems as $idx => $item): ?>
                                <div class="resource-row internet-row <?= $idx >= 3 ? 'resource-extra' : '' ?>" data-collection-row>
                                    <button type="button" class="inline-delete-row" onclick="eliminarFilaInfra(this)" title="Eliminar enlace" aria-label="Eliminar enlace"><i class="fas fa-trash"></i></button>
                                    <div class="internet-summary">
                                        <div class="internet-name">
                                            <span>Enlace</span>
                                            <b data-inline-field="internet_items[<?= $idx ?>][nombre]" data-inline-raw="<?= h(rawItemInfra($item['nombre'] ?? '')) ?>"><?= h(datoInfra($item['nombre'] ?? '', 'Enlace')) ?></b>
                                        </div>
                                        <div class="internet-kind-field">
                                            <span>Tipo</span>
                                            <b data-inline-field="internet_items[<?= $idx ?>][tipo]" data-inline-raw="<?= h(rawItemInfra($item['tipo'] ?? '')) ?>"><?= h(datoInfra($item['tipo'] ?? '', 'Fibra / satelital')) ?></b>
                                        </div>
                                    </div>
                                    <div class="internet-detail-grid">
                                        <div class="internet-field">
                                            <span>Proveedor</span>
                                            <b data-inline-field="internet_items[<?= $idx ?>][proveedor]" data-inline-raw="<?= h(rawItemInfra($item['proveedor'] ?? '')) ?>"><?= h(datoInfra($item['proveedor'] ?? '')) ?></b>
                                        </div>
                                        <div class="internet-field">
                                            <span>Velocidad</span>
                                            <b data-inline-field="internet_items[<?= $idx ?>][velocidad]" data-inline-raw="<?= h(rawItemInfra($item['velocidad'] ?? '')) ?>"><?= h(datoInfra($item['velocidad'] ?? '')) ?></b>
                                        </div>
                                        <div class="internet-field">
                                            <span>Costo</span>
                                            <b data-inline-field="internet_items[<?= $idx ?>][costo]" data-inline-raw="<?= h(rawItemInfra($item['costo'] ?? '')) ?>"><?= h(datoInfra(moneyInfra($item['costo'] ?? ''))) ?></b>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <?php if (!$internetItems): ?><div class="empty-compact">Sin enlaces registrados.</div><?php endif; ?>
                            <?php if (count($internetItems) > 3): ?><div class="resource-more">+ <?= count($internetItems) - 3 ?> enlace(s) más</div><?php endif; ?>
                        </div>
                        <div class="internet-add-panel" data-internet-add-panel>
                            <div class="internet-add-head">
                                <b>Nuevo enlace</b>
                                <button type="button" class="internet-add-close" onclick="cerrarPanelAgregarInternet(this)" title="Cerrar" aria-label="Cerrar"><i class="fas fa-xmark"></i></button>
                            </div>
                            <div class="internet-add-grid">
                                <label class="internet-add-field"><span>Enlace</span><input type="text" data-internet-add="nombre" placeholder="Ej: Principal"></label>
                                <label class="internet-add-field"><span>Proveedor</span><input type="text" data-internet-add="proveedor" placeholder="Ej: Claro"></label>
                                <label class="internet-add-field"><span>Velocidad</span><input type="text" data-internet-add="velocidad" placeholder="Ej: 200 MB"></label>
                                <label class="internet-add-field"><span>Costo</span><input type="text" data-internet-add="costo" placeholder="Ej: 300000"></label>
                                <label class="internet-add-field"><span>Tipo</span><select data-internet-add="tipo"><option value="Fibra">Fibra</option><option value="Satelital">Satelital</option><option value="Antena">Antena</option><option value="4G">4G</option><option value="Otro">Otro</option></select></label>
                                <button type="button" class="internet-add-save" onclick="confirmarAgregarInternet(this)"><i class="fas fa-plus"></i> Agregar al listado</button>
                            </div>
                        </div>
                        </div>
                    </div>
                </article>

                <article class="infra-card cyan infra-section-red">
                    <div class="infra-head">
                        <i class="fas fa-network-wired"></i><h2>Infraestructura</h2>
                        <?php
                            /* Los equipos de red de esta sucursal salen del inventario de red.
                               El enlace entra ahí ya filtrado, para editar la clave, la versión
                               o la dirección de acceso.

                               Se busca por el nombre con que están GUARDADOS, no por el de la
                               tabla de sucursales: acá la sucursal se llama "Santiago" y los
                               equipos están cargados como "Casa Matriz", así que buscar
                               "Santiago" no encontraría ninguno. */
                            $buscarEnRedes = $nombreSucursal;
                            foreach ($redesSucursal as $unoDeRed) {
                                $sucGuardada = trim((string)($unoDeRed['sucursal'] ?? ''));
                                if ($sucGuardada !== '') { $buscarEnRedes = $sucGuardada; break; }
                            }
                        ?>
                        <a class="infra-link-red" href="redes.php?q=<?= urlencode($buscarEnRedes) ?>"
                           title="Ver los <?= count($redesSucursal) ?> equipo(s) de red de <?= h($nombreSucursal) ?> en el Inventario de Red">
                            <i class="fas fa-arrow-up-right-from-square"></i>
                            <span><?= count($redesSucursal) ?> en Inventario de Red</span>
                        </a>
                        <?php if ($puedeEditarInfra): ?>
                            <div class="infra-actions">
                                <button type="button" class="infra-edit" onclick="editarPlanillaInfra(this, 'red')"><i class="fas fa-plus"></i><span>Agregar</span></button>
                                <button type="button" class="infra-inline-cancel" onclick="cancelarTarjetaInfra(this)" title="Cancelar cambios" aria-label="Cancelar cambios"><i class="fas fa-xmark"></i><span>Cancelar</span></button>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="infra-body">
                        <?php if ($puedeEditarInfra) renderEditorInfraInline('red', $nombreSucursal); ?>

                        <?php /* La grilla espejo del inventario: las mismas filas, las mismas
                                 columnas y el mismo aspecto que en Inventario de Red. */ ?>
                        <?php renderGrillaRedInfra($redesSucursal, 'redes.php?q=' . urlencode($buscarEnRedes)); ?>

                        <?php
                        /*
                           Lo que se escribió a mano en esta ficha, si hay algo. Se muestra
                           aparte y con su rótulo para que se note que no viene del
                           inventario: son las filas que se cargaron acá antes de que
                           existiera el inventario de red.
                        */
                        if ($redItems):
                            $columnasRedInfra = [
                                ['key' => 'nombre', 'label' => 'Nombre', 'fallback' => 'Sin nombre', 'ancho' => '1.3fr'],
                                ['key' => 'tipo', 'label' => 'Tipo', 'fallback' => 'Sin tipo', 'ancho' => '.9fr'],
                                ['key' => 'modelo', 'label' => 'Modelo', 'fallback' => 'Sin modelo', 'ancho' => '1.2fr'],
                                ['key' => 'ip', 'label' => 'IP', 'fallback' => '—', 'ancho' => '.9fr'],
                                ['key' => 'bocas', 'label' => 'Bocas', 'fallback' => '—', 'ancho' => '.5fr'],
                                ['key' => 'estado', 'label' => 'Estado', 'fallback' => 'Sin estado', 'ancho' => '1fr'],
                            ];
                            foreach ($redColumnasPropias as $idColumnaInfra => $nombreColumnaInfra) {
                                foreach ($redItems as $itemOtroInfra) {
                                    if (valorInfraUtil($itemOtroInfra[$idColumnaInfra] ?? '')) {
                                        $columnasRedInfra[] = ['key' => $idColumnaInfra, 'label' => $nombreColumnaInfra, 'fallback' => '—', 'ancho' => '.9fr'];
                                        break;
                                    }
                                }
                            }
                        ?>
                            <div class="puntos-detalle">
                                <span class="infra-sub-title">Agregados a mano en esta ficha &middot; <?= count($redItems) ?></span>
                                <?php renderListaInfra($redItems, $columnasRedInfra, '', 5); ?>
                            </div>
                        <?php endif; ?>
                        <?php foreach ([
                            ['items' => $puntosRedItems, 'titulo' => 'Puntos de red', 'malos' => $puntosRedNoOperativos, 'columnas' => $puntosRedColumnas],
                            ['items' => $puntosElectricosItems, 'titulo' => 'Puntos el&eacute;ctricos', 'malos' => $puntosElectricosNoOperativos, 'columnas' => $puntosElectricosColumnas],
                        ] as $bloquePuntos): ?>
                            <?php if (!$bloquePuntos['items']) continue; ?>
                            <div class="puntos-detalle">
                                <span class="infra-sub-title"><?= $bloquePuntos['titulo'] ?> &middot; <?= (int)$bloquePuntos['malos'] ?> malo(s)</span>
                                <?php
                                $columnasPuntosInfra = [
                                    ['key' => 'totales', 'label' => 'Totales', 'fallback' => '—', 'ancho' => '1fr'],
                                    ['key' => 'malos', 'label' => 'Malos', 'fallback' => '—', 'ancho' => '1fr'],
                                    ['key' => 'buenos', 'label' => 'Buenos', 'fallback' => '—', 'ancho' => '1fr'],
                                ];
                                foreach ($bloquePuntos['columnas'] as $idColPunto => $nombreColPunto) {
                                    foreach ($bloquePuntos['items'] as $itemPunto) {
                                        if (valorInfraUtil($itemPunto[$idColPunto] ?? '')) {
                                            $columnasPuntosInfra[] = ['key' => $idColPunto, 'label' => $nombreColPunto, 'fallback' => '—', 'ancho' => '.9fr'];
                                            break;
                                        }
                                    }
                                }
                                renderListaInfra($bloquePuntos['items'], $columnasPuntosInfra, '', 3);
                                ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </article>

                <article class="infra-card purple infra-section-impresion">
                    <div class="infra-head">
                        <i class="fas fa-print"></i><h2>Impresión</h2><span class="infra-count"><?= count($impresorasSucursal) ?></span>
                        <?php /* Las impresoras se agregan en su maestro: acá solo el lápiz por fila. */ ?>
                    </div>
                    <div class="infra-body">
                        <?php /* Este listado es el reflejo del maestro de impresoras: se edita allá. */ ?>
                        <div class="resource-list printer-list-scroll" data-resource-list>
                            <?php foreach ($impresorasSucursal as $impresoraFila): ?>
                                <?php
                                $vidaUtilFila = (int)($impresoraFila['vida_util_copias'] ?? 0);
                                $contadorFila = (int)($impresoraFila['ultimo_contador'] ?? 0);
                                $estadoFila = datoInfra($impresoraFila['estado'] ?? '', (int)($impresoraFila['mal_estado'] ?? 0) === 1 ? 'Revisar' : 'Activo');
                                $ubicacionFila = trim((string)($impresoraFila['ubicacion_fisica'] ?? ''));
                                ?>
                                <div class="resource-row">
                                    <div class="resource-main">
                                        <b class="printer-title">
                                            <span class="printer-model"><?= h(datoInfra($impresoraFila['modelo'] ?? '', 'Impresora')) ?></span>
                                            <?php if ($ubicacionFila !== ''): ?>
                                                <span class="printer-separator">-</span>
                                                <span class="printer-location"><?= h($ubicacionFila) ?></span>
                                            <?php endif; ?>
                                        </b>
                                        <span><?= h($estadoFila) ?></span>
                                        <?php /* Se abre el maestro en una ventana, sin salir de la sucursal. */ ?>
                                        <?php if ($puedeEditarInfra): ?>
                                            <button type="button" class="printer-edit-link"
                                                    onclick="abrirVentanaImpresora(<?= (int)($impresoraFila['id'] ?? 0) ?>, <?= h(json_encode(trim((string)($impresoraFila['modelo'] ?? '')) ?: 'impresora', JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>)"
                                                    title="Editar esta impresora sin salir de la sucursal"
                                                    aria-label="Editar esta impresora"><i class="fas fa-pen"></i></button>
                                        <?php endif; ?>
                                    </div>
                                    <div class="resource-meta">
                                        <span class="meta-part">HH: <b><?= h(datoInfra($impresoraFila['hh'] ?? '')) ?></b></span>
                                        <span class="meta-part">Compra: <?= h(fechaInfra($impresoraFila['fecha_compra'] ?? '')) ?></span>
                                        <span class="meta-part">IP: <?= h(datoInfra($impresoraFila['ip'] ?? '')) ?></span>
                                        <?php if ($vidaUtilFila > 0): ?>
                                            <span class="meta-part">Vida útil: <?= min(100, max(0, (int)round($contadorFila / $vidaUtilFila * 100))) ?>%</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <?php if (!$impresorasSucursal): ?><div class="empty-compact">Sin impresoras registradas.</div><?php endif; ?>
                        </div>
                    </div>
                </article>

                <article class="infra-card green infra-section-wifi">
                    <div class="infra-head">
                        <i class="fas fa-signal"></i><h2>UniFi / WiFi</h2><span class="infra-count"><?= (int)$wifiTotalEquipos ?></span>
                        <?php if ($puedeEditarInfra): ?>
                            <div class="infra-actions">
                                <button type="button" class="infra-edit" onclick="editarPlanillaInfra(this, 'wifi')"><i class="fas fa-plus"></i><span>Agregar</span></button>
                                <button type="button" class="infra-inline-cancel" onclick="cancelarTarjetaInfra(this)" title="Cancelar cambios" aria-label="Cancelar cambios"><i class="fas fa-xmark"></i><span>Cancelar</span></button>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="infra-body">
                        <?php if ($puedeEditarInfra) renderEditorInfraInline('wifi', $nombreSucursal); ?>
                        <?php
                        /* Todos dentro de una caja con scroll: son cincuenta en Valle Grande y
                           antes se cortaban en cuatro con un "+46 más" que no se sabía si
                           había más o si la lista quedaba inconclusa. La columna Cantidad
                           solo sale si alguna fila la usa (las del inventario no: cada fila
                           es un equipo). */
                        $columnasWifiInfra = [
                            ['key' => 'ubicacion', 'label' => 'Dónde está', 'fallback' => 'Sin ubicación', 'ancho' => '1.2fr'],
                            ['key' => 'modelo', 'label' => 'Modelo', 'fallback' => 'Sin modelo'],
                        ];
                        $hayCantidadWifi = false;
                        foreach ($wifiItems as $itemWifiCol) {
                            if (valorInfraUtil($itemWifiCol['cantidad'] ?? '')) { $hayCantidadWifi = true; break; }
                        }
                        if ($hayCantidadWifi) {
                            $columnasWifiInfra[] = ['key' => 'cantidad', 'label' => 'Cantidad', 'fallback' => '—', 'ancho' => '.5fr'];
                        }
                        $columnasWifiInfra[] = ['key' => 'estado', 'label' => 'Conectado a', 'fallback' => 'Sin registrar', 'ancho' => '1fr'];

                        renderListaInfra($wifiItems, $columnasWifiInfra, 'Sin equipos WiFi registrados.',
                                         max(1, count($wifiItems)), 'lista-scroll-infra');
                        ?>
                    </div>
                </article>

                <article class="infra-card infra-section-camaras">
                    <div class="infra-head">
                        <i class="fas fa-video"></i><h2>Cámaras / CCTV</h2><span class="infra-count"><?= h($camarasTotal !== '' ? $camarasTotal : '0') ?></span>
                        <?php /* Se editan en su maestro, abierto en una ventana encima. */ ?>
                        <?php if ($puedeEditarInfra): ?>
                            <div class="infra-actions">
                                <button type="button" class="infra-edit" onclick="abrirVentanaCamaras()"><i class="fas fa-plus"></i><span>Agregar</span></button>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="infra-body">
                        <?php
                        /* Usuario y clave del maestro de cámaras van como dos columnas
                           más de esta misma planilla; el lápiz lleva a camaras.php. */
                        $columnasCamarasInfra = [
                            ['key' => 'ubicacion', 'label' => 'Ubicación', 'fallback' => 'Sin ubicación', 'ancho' => 'minmax(0,1.1fr)'],
                            ['key' => 'marca_modelo', 'label' => 'Marca / Modelo', 'fallback' => 'Sin modelo', 'ancho' => 'minmax(0,1fr)'],
                            ['key' => 'tipo_equipo', 'label' => 'Tipo', 'fallback' => '—', 'ancho' => 'minmax(0,.9fr)'],
                            ['key' => 'estado', 'label' => 'Estado', 'fallback' => 'Sin estado', 'ancho' => 'minmax(0,.8fr)'],
                            ['key' => 'ip', 'label' => 'URL / IP', 'fallback' => 'Sin IP', 'ancho' => 'minmax(0,1.1fr)'],
                            ['key' => 'cam_clave', 'label' => 'Clave', 'fallback' => '—', 'ancho' => 'minmax(0,.9fr)'],
                        ];
                        /* Sin lápiz por fila: todo se edita en el maestro, que se abre
                           con el botón Agregar. */
                        ?>
                        <?php /* El acceso a la app y la nota van dentro de la misma
                                 planilla, como dos líneas al pie de la tabla. */ ?>
                        <?php
                        /* Sin recorte: si hay 6 cámaras se ven las 6. */
                        renderListaInfra($camarasItemsVista, $columnasCamarasInfra, 'Sin cámaras registradas.', max(4, count($camarasItemsVista)));
                        ?>
                        <?php /* La cantidad ya va en el número del título. */ ?>
                    </div>
                </article>

                <?php /* La tarjeta de Requerimientos de sucursal se saco de la vista. */ ?>

            </section>

            <?php /* Ventana para editar un PC sin salir de la vista de sucursal. */ ?>
            <?php if ($puedeEditarInfra): ?>
                <div class="ventana-equipo" id="ventanaEquipo" role="dialog" aria-modal="true" aria-labelledby="ventanaEquipoTitulo">
                    <div class="ventana-equipo-caja">
                        <div class="ventana-equipo-head">
                            <i class="fas fa-desktop"></i>
                            <b id="ventanaEquipoTitulo">Editar PC</b>
                            <button type="button" onclick="cerrarVentanaEquipoInfra()" title="Cerrar" aria-label="Cerrar"><i class="fas fa-xmark"></i></button>
                        </div>
                        <div class="ventana-equipo-cargando" id="ventanaEquipoCargando"><i class="fas fa-spinner fa-spin"></i> Cargando…</div>
                        <iframe id="ventanaEquipoMarco" title="Maestro de equipos"></iframe>
                    </div>
                </div>
            <?php endif; ?>

            <section class="report-prep<?= isset($_GET['informe_guardado']) ? ' has-message' : '' ?>" data-report-prep>
                <div class="report-prep-head">
                    <i class="fas fa-file-lines"></i>
                    <div class="report-prep-title">
                        <h2>Informe de levantamiento técnico TI</h2>
                        <p>La información automática se combina con las observaciones registradas para generar la plantilla de cuatro páginas.</p>
                    </div>
                    <div class="report-prep-actions">
                        <?php if ($puedeEditarInfra): ?>
                            <button type="button" class="report-prep-btn secondary" onclick="alternarFormularioInforme(this)" aria-expanded="false">
                                <i class="fas fa-pen"></i><span>Editar informe</span>
                            </button>
                        <?php endif; ?>
                        <a class="report-prep-btn" href="informe_sucursal.php?sucursal=<?= rawurlencode($nombreSucursal) ?>" target="_blank" rel="noopener">
                            <i class="fas fa-eye"></i><span>Vista previa</span>
                        </a>
                    </div>
                </div>

                <?php if (isset($_GET['informe_guardado'])): ?>
                    <div class="report-saved"><i class="fas fa-circle-check"></i> Datos del informe guardados correctamente.</div>
                <?php endif; ?>

                <?php if ($puedeEditarInfra): ?>
                    <form class="report-prep-form" method="POST" action="sucursales_infra.php">
                        <input type="hidden" name="action" value="save_sucursal_informe">
                        <input type="hidden" name="sucursal" value="<?= h($nombreSucursal) ?>">
                        <p class="report-form-note">Los datos de PC, red, WiFi e impresión se editan directamente en sus tarjetas. Completa aquí solamente la visita, procedimientos y conclusiones generales.</p>

                        <div class="report-form-grid">
                            <section class="report-form-section">
                                <h3>Datos de la visita</h3>
                                <div class="report-field-grid">
                                    <div class="report-field">
                                        <label for="informeFechaVisita">Fecha de visita</label>
                                        <input id="informeFechaVisita" type="date" name="fecha_visita" value="<?= h($informeTecnico['fecha_visita']) ?>">
                                    </div>
                                    <div class="report-field">
                                        <label for="informePreparadoPor">Preparado por</label>
                                        <input id="informePreparadoPor" type="text" name="preparado_por" value="<?= h($informeTecnico['preparado_por']) ?>" placeholder="Ej: Informática Treck">
                                    </div>
                                </div>
                            </section>


                            <section class="report-form-section">
                                <h3>Terminales Pocket</h3>
                                <div class="report-field-grid">
                                    <div class="report-field">
                                        <label for="informePocketTotal">Total asignadas</label>
                                        <input id="informePocketTotal" type="number" min="0" name="pocket_total" value="<?= h($informeTecnico['pocket_total']) ?>">
                                    </div>
                                    <div class="report-field">
                                        <label for="informePocketOperativas">Operativas</label>
                                        <input id="informePocketOperativas" type="number" min="0" name="pocket_operativas" value="<?= h($informeTecnico['pocket_operativas']) ?>">
                                    </div>
                                    <div class="report-field full">
                                        <label for="informePocketDanadas">Dañadas o extraviadas</label>
                                        <textarea id="informePocketDanadas" name="pocket_danadas" placeholder="Cantidad y detalle"><?= h($informeTecnico['pocket_danadas']) ?></textarea>
                                    </div>
                                    <div class="report-field full">
                                        <label for="informePocketUso">Utilización en terreno</label>
                                        <textarea id="informePocketUso" name="pocket_utilizacion" placeholder="Uso real, fallas y observaciones"><?= h($informeTecnico['pocket_utilizacion']) ?></textarea>
                                    </div>
                                </div>
                            </section>
                        </div>

                        <div class="report-form-actions">
                            <button type="button" class="cancel" onclick="cerrarFormularioInforme()">Cancelar</button>
                            <button type="submit" class="save"><i class="fas fa-floppy-disk"></i> Guardar informe</button>
                        </div>
                    </form>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </main>
</div>

<script>
const infraGrid = document.querySelector('.infra-grid');
const branchCard = document.querySelector('.infra-section-datos');
const pcCard = document.querySelector('.infra-section-pc');
const internetCard = document.querySelector('.infra-section-internet');
const printersCard = document.querySelector('.infra-section-impresion');
const wifiCard = document.querySelector('.infra-section-wifi');
const camerasCard = document.querySelector('.infra-section-camaras');
const redCard = document.querySelector('.infra-section-red');
if (infraGrid && pcCard && internetCard && redCard && printersCard && wifiCard && camerasCard) {
    const masonry = document.createElement('div');
    masonry.className = 'infra-masonry';
    const colLeft = document.createElement('div');
    colLeft.className = 'infra-masonry-col';
    const colRight = document.createElement('div');
    colRight.className = 'infra-masonry-col';
    colLeft.append(internetCard, redCard, wifiCard, camerasCard);
    colRight.append(pcCard, printersCard);
    masonry.append(colLeft, colRight);
    infraGrid.classList.add('is-masonry');
    infraGrid.replaceChildren(masonry);
}

const infraSucursalActual = <?= json_encode($nombreSucursal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const MAESTRO_META = {
    internet: {icon: 'fa-wifi', get card(){ return internetCard; }},
    red: {icon: 'fa-network-wired', get card(){ return redCard; }},
    impresion: {icon: 'fa-print', get card(){ return printersCard; }},
    wifi: {icon: 'fa-signal', get card(){ return wifiCard; }},
    camaras: {icon: 'fa-video', get card(){ return camerasCard; }}
};
let maestroSection = null;
let maestroItemSeq = {};

function maestroEsc(value){
    return String(value == null ? '' : value).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
}

/* $13.000.000 a partir de cualquier cosa que se escriba. */
function maestroMoneda(valor){
    const digitos = String(valor == null ? '' : valor).replace(/\D+/g, '');
    return digitos === '' ? '' : '$' + Number(digitos).toLocaleString('es-CL');
}

function maestroFormatoMoneda(input){
    const alFinal = input.selectionStart === input.value.length;
    input.value = maestroMoneda(input.value);
    if(alFinal) input.setSelectionRange(input.value.length, input.value.length);
}

function maestroControl(name, campo, value){
    value = value == null ? '' : value;
    // En la planilla el nombre de la columna va solo en la cabecera, así que
    // cada control lleva su etiqueta accesible.
    const etiqueta = ` aria-label="${maestroEsc(campo.label || '')}" title="${maestroEsc(campo.label || '')}"`;
    // Campo con sugerencias: se elige de la lista o se escribe otra cosa.
    if(campo.sugerencias && campo.sugerencias.length){
        const idLista = 'sug_' + String(name).replace(/[^a-zA-Z0-9]+/g, '_');
        const opts = campo.sugerencias.map(o => `<option value="${maestroEsc(o)}"></option>`).join('');
        return `<input type="text" name="${name}" value="${maestroEsc(value)}" placeholder="${maestroEsc(campo.placeholder || '')}" list="${idLista}"${etiqueta}><datalist id="${idLista}">${opts}</datalist>`;
    }
    /* Tipo con opción "Otro": si se elige Otro aparece al lado un campo para
       escribir cuál es, y eso queda como el tipo. */
    if(campo.conOtro && campo.options && campo.options.length){
        const norm = s => String(s).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
        const cur = String(value).trim();
        const conocido = campo.options.some(o => norm(o) === norm(cur));
        // "Otro" sin nombre escrito no es un nombre: el campo queda vacío.
        const soloOtro = norm(cur) === 'otro';
        const esOtro = cur !== '' && !conocido;
        const nombreLibre = (esOtro && !soloOtro) ? cur : '';
        const nombreOtro = String(name).replace(/\[([^\]]+)\]$/, '[$1_otro]');
        const vacio = `<option value=""${cur === '' ? ' selected' : ''}>Sin registrar</option>`;
        const opts = campo.options.map(o =>
            `<option value="${maestroEsc(o)}"${(conocido && norm(o) === norm(cur)) ? ' selected' : ''}>${maestroEsc(o)}</option>`).join('');
        /* Al elegir "Otro" el desplegable se esconde y en la misma casilla se
           escribe el nombre. Si se deja vacío, vuelve el desplegable. */
        return `<div class="celda-tipo">`
            + `<select name="${name}"${etiqueta} onchange="maestroAjustarFila(this)"${esOtro ? ' hidden' : ''}>${vacio}${opts}<option value="Otro"${esOtro ? ' selected' : ''}>Otro</option></select>`
            + `<input type="text" name="${nombreOtro}" value="${maestroEsc(nombreLibre)}" placeholder="Escribe qué es" aria-label="Nombre del equipo" onblur="maestroVolverAlTipo(this)"${esOtro ? '' : ' hidden'}>`
            + `</div>`;
    }
    /* Dato que viene de otro maestro (la credencial de la cámara): se ve en la
       planilla pero no se escribe acá, se corrige en su maestro. */
    if(campo.soloLectura){
        return `<input type="text" name="${name}" value="${maestroEsc(value)}" class="celda-calculada" readonly tabindex="-1"${etiqueta}>`;
    }
    // Casilla que se llena sola (los buenos): se ve, pero no se escribe.
    if(campo.calculado){
        return `<input type="text" name="${name}" value="${maestroEsc(value)}" class="celda-calculada" readonly tabindex="-1"${etiqueta}>`;
    }
    // Al escribir acá se recalcula la casilla que depende de este número.
    if(campo.calcula){
        return `<input type="text" name="${name}" value="${maestroEsc(value)}"${etiqueta} inputmode="numeric" oninput="maestroCalcularDerivado(this,'${maestroEsc(campo.calcula)}')">`;
    }
    // Monto: se muestra y se escribe como $13.000.000.
    if(campo.formato === 'money'){
        return `<input type="text" name="${name}" value="${maestroEsc(maestroMoneda(value))}" placeholder="${maestroEsc(campo.placeholder || '')}"${etiqueta} inputmode="numeric" oninput="maestroFormatoMoneda(this)">`;
    }
    if(campo.options && campo.options.length){
        const norm = s => String(s).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
        const cur = String(value);
        const conocido = campo.options.some(o => norm(o) === norm(cur));
        /* Si lo guardado no está en la lista se agrega como opción propia: un
           valor escrito antes (o con un typo) no se pierde al abrir el maestro. */
        const extra = conocido
            ? ''
            : (cur.trim() !== ''
                ? `<option value="${maestroEsc(cur)}" selected>${maestroEsc(cur)}</option>`
                : '<option value="" selected>Sin registrar</option>');
        const opts = campo.options.map(o => `<option value="${maestroEsc(o)}"${(conocido && norm(o) === norm(cur)) ? ' selected' : ''}>${maestroEsc(o)}</option>`).join('');
        return `<select name="${name}"${etiqueta}>${extra}${opts}</select>`;
    }
    return `<input type="text" name="${name}" value="${maestroEsc(value)}" placeholder="${maestroEsc(campo.placeholder || '')}"${etiqueta}>`;
}

function maestroScalarHtml(campo){
    const esTexto = /requerimiento|observ|justific|nota|detalle|problema/i.test(campo.name);
    const clase = esTexto ? 'maestro-field full' : 'maestro-field';
    const control = esTexto
        ? `<textarea name="${campo.name}" placeholder="${maestroEsc(campo.placeholder || 'Compra, renovación o mantención requerida')}">${maestroEsc(campo.value)}</textarea>`
        : maestroControl(campo.name, campo, campo.value);
    return `<div class="${clase}"><span>${maestroEsc(campo.label)}</span>${control}</div>`;
}

/* Una sección puede traer varios listados (ej: switches, puntos de red y
   puntos eléctricos). Se acepta también el formato antiguo de uno solo. */
function maestroColecciones(cfg){
    if(!cfg) return [];
    if(Array.isArray(cfg.colecciones)) return cfg.colecciones;
    return cfg.coleccion ? [cfg.coleccion] : [];
}

/* Columnas que el usuario agrega a una planilla: se guardan por listado y se
   comportan como una columna más (nombre editable en la propia cabecera). */
let maestroColumnasPropias = {};
let maestroColumnaSeq = 0;

function maestroCamposDe(col){
    const propias = (maestroColumnasPropias[col.name] || []).map(c => ({
        name: c.id, label: c.nombre || '', ancho: 'minmax(110px,1fr)', propia: true
    }));
    return (col.campos || []).concat(propias);
}

/* Anchos de columna de la planilla: cada campo puede pedir el suyo, y al final
   va la columna angosta del botón para borrar la fila. */
function maestroGridCols(col){
    const cols = maestroCamposDe(col).map(c => c.ancho || 'minmax(96px,1fr)');
    return cols.join(' ') + ' 32px';
}

function maestroCabeceraHtml(col){
    const cabeceras = maestroCamposDe(col).map(c => {
        if(!c.propia) return `<span>${maestroEsc(c.label)}</span>`;
        return `<span class="col-propia">`
            + `<input type="text" name="${maestroEsc(col.columnasKey)}[${maestroEsc(c.name)}]" value="${maestroEsc(c.label)}" placeholder="Nombre" aria-label="Nombre de la columna" onchange="maestroRenombrarColumna(this,'${maestroEsc(col.name)}','${maestroEsc(c.name)}')">`
            + `<button type="button" onclick="maestroQuitarColumna('${maestroEsc(col.name)}','${maestroEsc(c.name)}')" title="Quitar columna" aria-label="Quitar columna">&times;</button>`
            + `</span>`;
    }).join('');
    return `<div class="maestro-tabla-head" style="grid-template-columns:${maestroGridCols(col)}">${cabeceras}<span></span></div>`;
}

function maestroItemHtml(col, idx, item){
    const celdas = maestroCamposDe(col).map(campo =>
        `<div class="maestro-celda">${maestroControl(`${col.name}[${idx}][${campo.name}]`, campo, item ? item[campo.name] : '')}</div>`
    ).join('');
    /* Datos que viajan con la fila sin ocupar columna (el id de la cámara en su
       maestro). Un input hidden no participa de la grilla. */
    const ocultos = (col.ocultos || []).map(nombre =>
        `<input type="hidden" name="${col.name}[${idx}][${maestroEsc(nombre)}]" value="${maestroEsc(item ? (item[nombre] || '') : '')}">`
    ).join('');
    return `<div class="maestro-fila" data-item style="grid-template-columns:${maestroGridCols(col)}">
        ${celdas}${ocultos}
        <div class="maestro-celda acciones"><button type="button" class="maestro-fila-quitar" onclick="maestroQuitarItem(this)" title="Quitar fila" aria-label="Quitar fila"><i class="fas fa-trash"></i></button></div>
    </div>`;
}

/* Al elegir el tipo: aparece el "¿cuál?" si es Otro, y se tachan las casillas
   que ese tipo no usa (un firewall no tiene bocas). */
function maestroAjustarFila(control){
    const fila = control ? control.closest('.maestro-fila') : null;
    if(!fila || !maestroSection) return;
    const clave = (String(control.name).match(/^([^\[]+)/) || [])[1];
    const col = maestroColecciones(infraConfig[maestroSection]).find(c => c.name === clave);
    if(!col) return;
    const valor = String(control.value || '');

    const celdaTipo = control.closest('.celda-tipo');
    const libre = celdaTipo ? celdaTipo.querySelector('input') : null;
    if(libre){
        const esOtro = valor === 'Otro';
        libre.hidden = !esOtro;
        // El desplegable se hace a un lado: se escribe en la misma casilla.
        control.hidden = esOtro;
        if(!esOtro) libre.value = '';
        else libre.focus();
    }

    maestroCamposDe(col).forEach((campo, i) => {
        if(!campo.noAplicaA) return;
        const celda = fila.children[i];
        const campoControl = celda ? celda.querySelector('input, select') : null;
        if(!campoControl) return;
        const tachar = campo.noAplicaA.some(t => String(t).toLowerCase() === valor.toLowerCase());
        campoControl.disabled = tachar;
        celda.classList.toggle('tachado', tachar);
        if(tachar) campoControl.value = '';
    });
}

/* Los buenos son los totales menos los malos: se recalcula al escribir
   cualquiera de los dos. Si no hay total todavía, la casilla queda vacía. */
function maestroCalcularDerivado(control, destinoCampo){
    const fila = control ? control.closest('.maestro-fila') : null;
    if(!fila) return;
    const destino = fila.querySelector('[name$="[' + destinoCampo + ']"]');
    if(!destino) return;
    const numero = campo => {
        const c = fila.querySelector('[name$="[' + campo + ']"]');
        const limpio = c ? String(c.value).replace(/\D+/g, '') : '';
        return limpio === '' ? null : parseInt(limpio, 10);
    };
    const totales = numero('totales');
    if(totales === null){ destino.value = ''; return; }
    const malos = numero('malos');
    destino.value = String(Math.max(0, totales - (malos === null ? 0 : malos)));
}

function maestroAjustarFilas(){
    document.querySelectorAll('.celda-tipo select').forEach(maestroAjustarFila);
    // Al abrir la planilla los buenos ya se muestran calculados.
    document.querySelectorAll('.maestro-fila [name$="[totales]"]').forEach(c => maestroCalcularDerivado(c, 'buenos'));
}

/* Si el nombre escrito se borra, vuelve el desplegable de tipos. */
function maestroVolverAlTipo(input){
    if(String(input.value).trim() !== '') return;
    const celda = input.closest('.celda-tipo');
    const select = celda ? celda.querySelector('select') : null;
    if(!select) return;
    input.hidden = true;
    select.hidden = false;
    select.value = '';
    maestroAjustarFila(select);
}

/* Lo escrito en la planilla, para no perderlo al redibujar la tabla. */
function maestroLeerFilas(col){
    const tabla = document.querySelector('[data-items="' + col.name + '"]');
    if(!tabla) return [];
    return Array.from(tabla.querySelectorAll('.maestro-fila')).map(fila => {
        const datos = {};
        fila.querySelectorAll('[name]').forEach(control => {
            const campo = (String(control.name).match(/\[([^\]]+)\]$/) || [])[1];
            if(campo) datos[campo] = control.value;
        });
        return datos;
    });
}

function maestroRedibujarTabla(nombreColeccion){
    const col = maestroColecciones(infraConfig[maestroSection]).find(c => c.name === nombreColeccion);
    const tabla = document.querySelector('[data-items="' + nombreColeccion + '"]');
    if(!col || !tabla) return;
    const filas = maestroLeerFilas(col);
    tabla.innerHTML = maestroCabeceraHtml(col) + filas.map((f, i) => maestroItemHtml(col, i, f)).join('');
    maestroItemSeq[col.name] = filas.length;
    maestroAjustarFilas();
}

function maestroAgregarColumna(nombreColeccion){
    if(!maestroColumnasPropias[nombreColeccion]) maestroColumnasPropias[nombreColeccion] = [];
    if(maestroColumnasPropias[nombreColeccion].length >= 8) return;
    maestroColumnasPropias[nombreColeccion].push({id: 'c' + (++maestroColumnaSeq), nombre: ''});
    maestroRedibujarTabla(nombreColeccion);
    const nuevos = document.querySelectorAll('[data-items="' + nombreColeccion + '"] .col-propia input');
    const ultimo = nuevos[nuevos.length - 1];
    if(ultimo) ultimo.focus();
}

function maestroQuitarColumna(nombreColeccion, id){
    const lista = maestroColumnasPropias[nombreColeccion] || [];
    maestroColumnasPropias[nombreColeccion] = lista.filter(c => c.id !== id);
    maestroRedibujarTabla(nombreColeccion);
}

function maestroRenombrarColumna(input, nombreColeccion, id){
    const col = (maestroColumnasPropias[nombreColeccion] || []).find(c => c.id === id);
    if(col) col.nombre = input.value;
}

function maestroModalDialog(){
    let modal = document.getElementById('maestroModal');
    if(!modal){
        modal = document.createElement('div');
        modal.id = 'maestroModal';
        modal.className = 'maestro-modal';
        modal.innerHTML = '<div class="maestro-modal-backdrop" data-maestro-close></div><div class="maestro-modal-dialog" id="maestroDialog"></div>';
        document.body.appendChild(modal);
        modal.querySelector('[data-maestro-close]').addEventListener('click', cerrarMaestro);
    }
    return modal;
}

function abrirMaestro(section){
    const cfg = (typeof infraConfig !== 'undefined') ? infraConfig[section] : null;
    if(!cfg) return;
    cerrarMaestro();
    maestroSection = section;
    const modal = maestroModalDialog();
    const dialog = modal.querySelector('#maestroDialog');
    const meta = MAESTRO_META[section] || {};
    const cols = maestroColecciones(cfg).filter(c => c.campos && c.campos.length);
    const hasCollection = cols.length > 0;
    maestroItemSeq = {};
    maestroColumnasPropias = {};
    cols.forEach(col => {
        // Columnas propias guardadas para este listado.
        maestroColumnasPropias[col.name] = Object.keys(col.columnasPropias || {}).map(id => ({
            id: id, nombre: col.columnasPropias[id]
        }));
        maestroColumnasPropias[col.name].forEach(c => {
            const n = parseInt(String(c.id).replace(/\D+/g, ''), 10);
            if(n > maestroColumnaSeq) maestroColumnaSeq = n;
        });
    });
    const collectionBlock = cols.map(col => {
        const items = col.items || [];
        // Solo se muestran los registros que ya tienen datos: las filas nuevas
        // se piden con el botón de abajo.
        const enBlanco = (typeof col.filasVacias === 'number') ? col.filasVacias : 0;
        let html = items.map((it, i) => maestroItemHtml(col, i, it)).join('');
        for(let i = 0; i < enBlanco; i++) html += maestroItemHtml(col, items.length + i, null);
        maestroItemSeq[col.name] = items.length + enBlanco;
        const botonColumna = col.columnasKey
            ? `<button type="button" class="maestro-col-add" onclick="maestroAgregarColumna('${maestroEsc(col.name)}')" title="Agregar una columna a esta planilla"><i class="fas fa-plus"></i> Columna</button>`
            : '';
        return `
            <p class="maestro-section-title">${maestroEsc(col.label || 'Registros')}${botonColumna}</p>
            <div class="maestro-tabla" data-items="${maestroEsc(col.name)}">${maestroCabeceraHtml(col)}${html || '<p class="maestro-empty">Sin registros todavía. Usa el botón de abajo para agregar.</p>'}</div>
            <button type="button" class="maestro-add-enlace" onclick="maestroAgregarItem('${maestroEsc(col.name)}')"><i class="fas fa-plus"></i> Agregar</button>`;
    }).join('');
    const camposHtml = (cfg.campos || []).map(maestroScalarHtml).join('');
    // Un camposTitulo vacío a propósito deja los campos sin encabezado.
    const camposTitulo = (typeof cfg.camposTitulo === 'string') ? cfg.camposTitulo : 'Datos generales';
    const tituloCampos = (hasCollection && camposTitulo !== '') ? `<p class="maestro-section-title">${maestroEsc(camposTitulo)}</p>` : '';
    const camposBlock = camposHtml ? `${tituloCampos}<div class="maestro-grid-2">${camposHtml}</div>` : '';
    const hint = cfg.informeHint ? `<div class="maestro-informe-hint"><i class="fas fa-file-lines" aria-hidden="true"></i> ${maestroEsc(cfg.informeHint)}</div>` : '';
    dialog.innerHTML = `<form class="maestro" method="POST" action="sucursales_infra.php">
        <input type="hidden" name="action" value="save_infra_admin">
        <input type="hidden" name="sucursal" value="${maestroEsc(infraSucursalActual)}">
        <input type="hidden" name="section" value="${maestroEsc(section)}">
        <div class="maestro-head">
            <i class="fas ${meta.icon || 'fa-pen'}"></i><h3>Editar ${maestroEsc(cfg.titulo || '')}</h3>
            <button type="button" class="maestro-close" onclick="cerrarMaestro()" aria-label="Cerrar"><i class="fas fa-xmark"></i></button>
        </div>
        <div class="maestro-body">
            ${hint}
            ${collectionBlock}
            ${camposBlock}
        </div>
        <div class="maestro-actions">
            <button type="submit" class="maestro-save"><i class="fas fa-save"></i> Guardar cambios</button>
            <button type="button" class="maestro-cancel" onclick="cerrarMaestro()">Cancelar</button>
        </div>
    </form>`;
    // Con planillas el modal necesita más ancho; sin ellas queda angosto.
    dialog.classList.toggle('ancho', hasCollection);
    maestroAjustarFilas();
    modal.classList.add('is-open');
    document.body.classList.add('maestro-abierto');
    if(meta.card) meta.card.classList.add('is-maestro-active');
    const primero = dialog.querySelector('input, select, textarea');
    if(primero) primero.focus({preventScroll: true});
}

function cerrarMaestro(){
    const modal = document.getElementById('maestroModal');
    if(modal){
        modal.classList.remove('is-open');
        const dialog = modal.querySelector('#maestroDialog');
        if(dialog) dialog.innerHTML = '';
    }
    document.body.classList.remove('maestro-abierto');
    document.querySelectorAll('.infra-card.is-maestro-active').forEach(c => c.classList.remove('is-maestro-active'));
    maestroSection = null;
}

function maestroAgregarItem(nombreColeccion, valorInicial){
    if(!maestroSection) return;
    const cols = maestroColecciones(infraConfig[maestroSection]);
    const col = nombreColeccion ? cols.find(c => c.name === nombreColeccion) : cols[0];
    if(!col) return;
    const cont = document.querySelector('[data-items="' + col.name + '"]');
    if(!cont) return;
    const vacio = cont.querySelector('.maestro-empty');
    if(vacio) vacio.remove();
    if(typeof maestroItemSeq[col.name] !== 'number') maestroItemSeq[col.name] = (col.items || []).length;
    const campos = col.campos || [];
    const item = (valorInicial && campos.length) ? {[campos[0].name]: valorInicial} : null;
    cont.insertAdjacentHTML('beforeend', maestroItemHtml(col, maestroItemSeq[col.name]++, item));
    const fila = cont.lastElementChild;
    if(!fila) return;
    // Si ya se eligió el tipo, el cursor va al campo siguiente.
    const controles = fila.querySelectorAll('input, select');
    const destino = (item && controles.length > 1) ? controles[1] : controles[0];
    if(destino) destino.focus();
}

function maestroQuitarItem(btn){
    const fila = btn ? btn.closest('[data-item]') : null;
    if(!fila) return;
    /* Si la fila es una cámara del maestro, su id viaja para borrarla allá. */
    const idCam = fila.querySelector('[name$="[cam_id]"]');
    if(idCam && idCam.value){
        if(!confirm('¿Borrar esta cámara del maestro? Deja de existir en todo el sistema.')) return;
        const form = fila.closest('form');
        if(form){
            let oculto = form.querySelector('[name="camaras_eliminar"]');
            if(!oculto){
                oculto = document.createElement('input');
                oculto.type = 'hidden';
                oculto.name = 'camaras_eliminar';
                form.appendChild(oculto);
            }
            oculto.value = oculto.value ? (oculto.value + ',' + idCam.value) : idCam.value;
        }
    }
    fila.remove();
}

const sucursales = <?= json_encode($sucursalesBusqueda, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const infraConfig = <?= json_encode([
    'datos' => [
        'titulo' => 'Datos de la sucursal',
        'campos' => [
            ['name' => 'encargado', 'label' => 'Encargado', 'value' => $datosEncargado],
            ['name' => 'estado', 'label' => 'Estado', 'value' => $datosEstado],
            ['name' => 'direccion', 'label' => 'Dirección', 'value' => $datosDireccion],
            ['name' => 'ultima_revision', 'label' => 'Última revisión', 'value' => $datosRevision],
        ]
    ],
    'internet' => [
        'titulo' => 'Internet',
        'coleccion' => [
            'name' => 'internet_items',
            'label' => 'Enlaces de internet',
            'itemLabel' => 'Enlace',
            'items' => $internetItems,
            'campos' => [
                // Anchos ajustados para que la planilla quepa dentro de la tarjeta.
                ['name' => 'nombre', 'label' => 'Enlace', 'options' => ['Enlace principal', 'Enlace respaldo'], 'ancho' => 'minmax(88px,1.3fr)'],
                ['name' => 'tipo', 'label' => 'Tipo', 'ancho' => 'minmax(78px,1fr)'],
                ['name' => 'proveedor', 'label' => 'Proveedor', 'ancho' => 'minmax(80px,1fr)'],
                ['name' => 'velocidad', 'label' => 'Velocidad', 'ancho' => 'minmax(76px,1fr)'],
                ['name' => 'costo', 'label' => 'Costo', 'ancho' => 'minmax(84px,1fr)', 'formato' => 'money'],
            ],
        ],
    ],
    'red' => [
        'titulo' => 'Infraestructura',
        'campos' => [],
        'colecciones' => [
            [
                'name' => 'red_items',
                'label' => 'Equipos de red',
                'itemLabel' => 'Equipo',
                'items' => $redItems,
                'columnasKey' => 'red_columnas',
                'columnasPropias' => $redColumnasPropias,
                'campos' => [
                    [
                        'name' => 'tipo',
                        'label' => 'Tipo',
                        // Anchos ajustados para que la planilla quepa en la tarjeta.
                        'ancho' => 'minmax(104px,1.3fr)',
                        'options' => ['Firewall', 'Switch'],
                        'conOtro' => true,
                    ],
                    ['name' => 'modelo', 'label' => 'Modelo', 'ancho' => 'minmax(100px,1.4fr)'],
                    // Un firewall no tiene bocas: la casilla se tacha.
                    ['name' => 'bocas', 'label' => 'Bocas', 'ancho' => 'minmax(54px,.5fr)', 'noAplicaA' => ['Firewall']],
                    ['name' => 'estado', 'label' => 'Estado', 'options' => ['Operativo', 'Con fallas', 'Fuera de servicio'], 'ancho' => 'minmax(92px,1fr)'],
                ],
            ],
            [
                'name' => 'puntos_red_items',
                'label' => 'Puntos de red · ' . $puntosRedNoOperativos . ' malo(s)',
                'itemLabel' => 'Punto de red',
                'items' => $puntosRedItems,
                'columnasKey' => 'puntos_red_columnas',
                'columnasPropias' => $puntosRedColumnas,
                'campos' => [
                    // Los buenos salen de totales menos malos, no se escriben.
                    ['name' => 'totales', 'label' => 'Totales', 'ancho' => 'minmax(84px,1fr)', 'calcula' => 'buenos'],
                    ['name' => 'malos', 'label' => 'Malos', 'ancho' => 'minmax(84px,1fr)', 'calcula' => 'buenos'],
                    ['name' => 'buenos', 'label' => 'Buenos', 'ancho' => 'minmax(84px,1fr)', 'calculado' => true],
                ],
            ],
            [
                'name' => 'puntos_electricos_items',
                'label' => 'Puntos eléctricos · ' . $puntosElectricosNoOperativos . ' malo(s)',
                'itemLabel' => 'Punto eléctrico',
                'items' => $puntosElectricosItems,
                'columnasKey' => 'puntos_electricos_columnas',
                'columnasPropias' => $puntosElectricosColumnas,
                'campos' => [
                    ['name' => 'totales', 'label' => 'Totales', 'ancho' => 'minmax(84px,1fr)', 'calcula' => 'buenos'],
                    ['name' => 'malos', 'label' => 'Malos', 'ancho' => 'minmax(84px,1fr)', 'calcula' => 'buenos'],
                    ['name' => 'buenos', 'label' => 'Buenos', 'ancho' => 'minmax(84px,1fr)', 'calculado' => true],
                ],
            ],
        ],
    ],
    'impresion' => [
        'titulo' => 'Impresión',
        'informeHint' => 'El listado de impresoras se pre-completa desde la base de datos de Impresoras (tipo, IP, fecha, vida útil). Puedes ajustarlo aquí.',
        'campos' => [],
        'coleccion' => [
            'name' => 'impresion_items',
            'label' => 'Impresoras',
            'itemLabel' => 'Impresora',
            'items' => $impresionItems,
            'campos' => [
                ['name' => 'nombre', 'label' => 'Modelo / Nombre', 'ancho' => 'minmax(150px,2fr)'],
                ['name' => 'tipo', 'label' => 'Tipo', 'options' => ['Produccion', 'Respaldo', 'Manual'], 'ancho' => 'minmax(105px,1fr)'],
                ['name' => 'ubicacion', 'label' => 'Ubicación', 'ancho' => 'minmax(120px,1.4fr)'],
                ['name' => 'estado', 'label' => 'Estado', 'ancho' => 'minmax(95px,1fr)'],
                ['name' => 'ip', 'label' => 'IP', 'placeholder' => '10.100.1.242', 'ancho' => 'minmax(110px,1fr)'],
                ['name' => 'fecha_compra', 'label' => 'Compra', 'placeholder' => 'AAAA-MM-DD', 'ancho' => 'minmax(100px,1fr)'],
                ['name' => 'vida_util', 'label' => 'Vida útil', 'placeholder' => '85%', 'ancho' => 'minmax(75px,.7fr)'],
            ],
        ],
    ],
    'wifi' => [
        'titulo' => 'UniFi / WiFi',
        'campos' => [],
        'coleccion' => [
            'name' => 'wifi_items',
            'label' => 'Equipos WiFi / Access points',
            'itemLabel' => 'Equipo',
            'items' => $wifiItems,
            'campos' => [
                // Anchos ajustados para que la planilla quepa dentro de la tarjeta.
                ['name' => 'ubicacion', 'label' => 'Ubicación', 'ancho' => 'minmax(96px,1.2fr)'],
                ['name' => 'modelo', 'label' => 'Modelo', 'ancho' => 'minmax(90px,1.1fr)'],
                ['name' => 'cantidad', 'label' => 'Cantidad', 'ancho' => 'minmax(64px,.6fr)'],
                ['name' => 'estado', 'label' => 'Estado', 'options' => ['Operativo', 'Con fallas', 'Fuera de servicio'], 'ancho' => 'minmax(88px,1fr)'],
            ],
        ],
    ],
    'camaras' => [
        'titulo' => 'Cámaras / CCTV',
        'campos' => [],
        'coleccion' => [
            'name' => 'camaras_items',
            'label' => 'Cámaras',
            'itemLabel' => 'Cámara',
            'items' => $camarasItemsEditor,
            // El id de la cámara en su maestro viaja oculto en cada fila.
            'ocultos' => ['cam_id'],
            'campos' => [
                /* Son las mismas columnas del maestro de cámaras: lo que se
                   escriba acá se guarda allá, y lo que se cambie allá se ve acá.
                   Anchos chicos para que quepan sin barra de desplazamiento. */
                ['name' => 'ubicacion', 'label' => 'Ubicación', 'ancho' => 'minmax(54px,1.1fr)'],
                ['name' => 'marca_modelo', 'label' => 'Marca', 'ancho' => 'minmax(50px,1fr)'],
                ['name' => 'tipo_equipo', 'label' => 'Tipo', 'ancho' => 'minmax(50px,.9fr)'],
                ['name' => 'estado', 'label' => 'Estado', 'options' => ['Activa', 'Mala', 'Fuera de servicio'], 'ancho' => 'minmax(54px,1fr)'],
                ['name' => 'ip', 'label' => 'URL / IP', 'ancho' => 'minmax(54px,1.1fr)'],
                ['name' => 'cam_clave', 'label' => 'Clave', 'ancho' => 'minmax(60px,1fr)'],
            ],
        ],
    ],
    'observaciones' => [
        'titulo' => 'Requerimientos de sucursal',
        'informeHint' => 'En el informe PDF: esto llena la SECCIÓN 6 (Observaciones y Nuevos Requerimientos). Escribe un requerimiento por línea.',
        'campos' => [
            ['name' => 'observaciones', 'label' => 'Requerimientos de sucursal', 'value' => $observacionesTexto, 'placeholder' => 'Un requerimiento por línea. Ej: Jefe de sucursal solicita un puesto de trabajo nuevo.'],
        ],
    ],
    'ups' => [
        'titulo' => 'UPS / Energía TI',
        'informeHint' => 'Nota: UPS / Energía TI no tiene una sección propia en el informe PDF; queda registrado solo aquí.',
        'campos' => [],
        'coleccion' => [
            'name' => 'ups_items',
            'label' => 'UPS y respaldo eléctrico',
            'itemLabel' => 'UPS',
            'items' => $upsItems,
            'campos' => [
                ['name' => 'nombre', 'label' => 'Nombre'],
                ['name' => 'modelo', 'label' => 'Marca / Modelo'],
                ['name' => 'ubicacion', 'label' => 'Ubicación'],
                ['name' => 'respaldo', 'label' => 'Respaldo estimado'],
                ['name' => 'equipos_protegidos', 'label' => 'Equipos protegidos'],
                ['name' => 'estado', 'label' => 'Estado batería'],
            ],
        ],
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

function alternarFormularioInforme(button){
    const panel = button ? button.closest('[data-report-prep]') : null;
    if(!panel) return;
    const abrir = !panel.classList.contains('is-open');
    panel.classList.toggle('is-open', abrir);
    button.setAttribute('aria-expanded', abrir ? 'true' : 'false');
    const label = button.querySelector('span');
    if(label) label.textContent = abrir ? 'Cerrar edición' : 'Editar informe';
    if(abrir) panel.scrollIntoView({behavior:'smooth', block:'start'});
}

function cerrarFormularioInforme(){
    const panel = document.querySelector('[data-report-prep]');
    if(!panel) return;
    panel.classList.remove('is-open');
    const button = panel.querySelector('[aria-expanded]');
    if(button){
        button.setAttribute('aria-expanded', 'false');
        const label = button.querySelector('span');
        if(label) label.textContent = 'Editar informe';
    }
}

function normalizarBusqueda(v){
    return String(v || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'').replace(/[^a-z0-9 ]+/g,' ').replace(/\s+/g,' ').trim();
}

function abrirSucursal(nombre){
    if(!nombre) return;
    window.location.href = 'sucursales_infra.php?sucursal=' + encodeURIComponent(nombre);
}

function configurarBuscadorSucursal(wrapper){
    const input = wrapper.querySelector('input');
    const results = wrapper.querySelector('.branch-results');
    if(!input || !results) return;

    function render(){
        const q = normalizarBusqueda(input.value);
        results.innerHTML = '';
        if(q.length < 1){
            results.style.display = 'none';
            return;
        }
        const items = sucursales.filter(s => {
            return normalizarBusqueda((s.nombre || '') + ' ' + (s.zona || '')).includes(q);
        }).slice(0, 12);

        if(!items.length){
            results.innerHTML = '<div class="branch-result" style="cursor:default;"><div><b>Sin resultados</b><small>No hay sucursales con ese texto.</small></div></div>';
            results.style.display = 'block';
            return;
        }

        items.forEach(s => {
            const item = document.createElement('div');
            item.className = 'branch-result';
            item.innerHTML = `<div><b>${escapeHtml(s.nombre)}</b><small>${escapeHtml(s.zona || 'Sin zona')}</small></div><span>Abrir</span>`;
            item.onclick = () => abrirSucursal(s.nombre);
            results.appendChild(item);
        });
        results.style.display = 'block';
    }

    input.addEventListener('input', render);
    input.addEventListener('focus', render);
    input.addEventListener('keydown', e => {
        if(e.key === 'Enter'){
            e.preventDefault();
            const q = normalizarBusqueda(input.value);
            const first = sucursales.find(s => normalizarBusqueda((s.nombre || '') + ' ' + (s.zona || '')).includes(q));
            if(first) abrirSucursal(first.nombre);
        }
    });
}

function escapeHtml(v){
    return String(v || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;');
}

let infraItemSequence = 0;

const infraInlineRows = {
    internet: {
        title: 'nombre', badge: 'tipo', meta: ['proveedor', 'velocidad', 'costo'],
        fallback: {nombre: 'Enlace nuevo', tipo: 'Fibra / satelital', proveedor: 'Proveedor', velocidad: 'Velocidad', costo: 'Costo'}
    },
    impresion: {
        title: 'nombre', badge: 'estado', meta: ['fecha_compra', 'ubicacion', 'ip'],
        fallback: {nombre: 'Impresora nueva', estado: 'Estado', fecha_compra: 'Fecha de compra', ubicacion: 'Ubicación', ip: 'IP'}
    },
    wifi: {
        title: 'nombre', badge: 'estado', meta: ['tipo', 'modelo', 'ssid', 'proposito', 'calidad', 'ubicacion'],
        fallback: {nombre: 'Red / AP nuevo', estado: 'Estado', tipo: 'Tipo', modelo: 'Modelo', ssid: 'SSID', proposito: 'Propósito', calidad: 'Calidad y cobertura', ubicacion: 'Ubicación'}
    },
    camaras: {
        title: 'nombre', badge: 'estado', meta: ['marca_modelo', 'ubicacion', 'grabacion', 'retencion', 'chip'],
        fallback: {nombre: 'Cámara / NVR nuevo', estado: 'Estado', marca_modelo: 'Marca / modelo', ubicacion: 'Ubicación', grabacion: 'Grabación', retencion: 'Retención', chip: 'Chip / SIM'}
    },
    ups: {
        title: 'nombre', badge: 'estado', meta: ['modelo', 'ubicacion', 'respaldo', 'equipos_protegidos'],
        fallback: {nombre: 'UPS nueva', estado: 'Estado', modelo: 'Modelo', ubicacion: 'Ubicación', respaldo: 'Respaldo', equipos_protegidos: 'Equipos protegidos'}
    }
};

const infraEmptyMessages = {
    internet: 'Sin enlaces registrados.',
    impresion: 'Sin impresoras registradas.',
    wifi: 'Sin redes o puntos WiFi registrados.',
    camaras: 'Sin cámaras o NVR registrados.',
    ups: 'Sin UPS registradas.'
};

function textoCampoInfra(field){
    return String(field.textContent || '').replace(/\s+/g, ' ').trim();
}

function activarCampoInline(field){
    if(!field || field.dataset.inlineBound === '1') return;
    field.dataset.inlineBound = '1';
    field.dataset.inlinePlaceholder = textoCampoInfra(field) || 'Sin registrar';
    field.dataset.inlineEmpty = (field.dataset.inlineRaw || '') === '' ? '1' : '0';
    field.contentEditable = 'true';
    field.spellcheck = false;

    field.addEventListener('focus', () => {
        if(field.dataset.inlineEmpty === '1') field.textContent = '';
    });
    field.addEventListener('input', () => {
        field.dataset.inlineEmpty = textoCampoInfra(field) === '' ? '1' : '0';
    });
    field.addEventListener('blur', () => {
        if(textoCampoInfra(field) === ''){
            field.dataset.inlineEmpty = '1';
            field.textContent = field.dataset.inlinePlaceholder || 'Sin registrar';
        }
    });
    field.addEventListener('keydown', event => {
        if(event.key === 'Enter'){
            event.preventDefault();
            field.blur();
        }
    });
    field.addEventListener('paste', event => {
        event.preventDefault();
        document.execCommand('insertText', false, (event.clipboardData || window.clipboardData).getData('text'));
    });
}

function valorCampoInline(field){
    return field.dataset.inlineEmpty === '1' ? '' : textoCampoInfra(field);
}

function actualizarContadorTarjeta(card){
    const count = card ? card.querySelectorAll('[data-collection-row]').length : 0;
    const counter = card ? card.querySelector('.infra-count') : null;
    if(counter) counter.textContent = String(count);
}

function crearCampoVisibleInfra(tag, name, fallback, className = ''){
    const field = document.createElement(tag);
    if(className) field.className = className;
    field.dataset.inlineField = name;
    field.dataset.inlineRaw = '';
    field.textContent = fallback || 'Sin registrar';
    activarCampoInline(field);
    return field;
}

function mostrarPanelAgregarInternet(button){
    const card = button ? button.closest('.infra-card') : null;
    if(!card || !card.classList.contains('is-editing')) return;
    card.classList.add('is-adding-internet');
    const first = card.querySelector('[data-internet-add="nombre"]');
    if(first) first.focus();
}

function cerrarPanelAgregarInternet(button){
    const card = button ? button.closest('.infra-card') : null;
    if(!card) return;
    card.classList.remove('is-adding-internet');
    card.querySelectorAll('[data-internet-add]').forEach(field => {
        if(field.tagName === 'SELECT') field.value = 'Fibra';
        else field.value = '';
    });
}

function crearCampoInternetLista(name, value, fallback){
    const field = document.createElement('b');
    field.dataset.inlineField = name;
    field.dataset.inlineRaw = '';
    field.textContent = (value || '').trim() || fallback || 'Sin registrar';
    return field;
}

function crearFilaInternetListado(card, values){
    const config = infraConfig && infraConfig.internet;
    const collection = config && config.coleccion;
    const list = card ? card.querySelector('[data-resource-list]') : null;
    if(!card || !collection || !list) return;

    list.querySelectorAll('.empty-compact, .resource-more').forEach(item => item.remove());
    if(!list.querySelector('.internet-table-head')){
        const head = document.createElement('div');
        head.className = 'internet-table-head';
        head.setAttribute('aria-hidden', 'true');
        ['Enlace', 'Proveedor', 'Velocidad', 'Costo', 'Tipo'].forEach(label => {
            const span = document.createElement('span');
            span.textContent = label;
            head.appendChild(span);
        });
        list.appendChild(head);
    }
    const index = `new_${Date.now()}_${infraItemSequence++}`;
    const fieldName = field => `${collection.name}[${index}][${field}]`;

    const row = document.createElement('div');
    row.className = 'resource-row internet-row';
    row.dataset.collectionRow = '';

    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'inline-delete-row';
    remove.title = 'Eliminar enlace';
    remove.setAttribute('aria-label', 'Eliminar enlace');
    remove.innerHTML = '<i class="fas fa-trash"></i>';
    remove.addEventListener('click', () => eliminarFilaInfra(remove));

    const summary = document.createElement('div');
    summary.className = 'internet-summary';
    const nameWrap = document.createElement('div');
    nameWrap.className = 'internet-name';
    nameWrap.innerHTML = '<span>Enlace</span>';
    nameWrap.appendChild(crearCampoInternetLista(fieldName('nombre'), values.nombre, 'Enlace'));
    const typeWrap = document.createElement('div');
    typeWrap.className = 'internet-kind-field';
    typeWrap.innerHTML = '<span>Tipo</span>';
    typeWrap.appendChild(crearCampoInternetLista(fieldName('tipo'), values.tipo, 'Fibra'));
    summary.appendChild(nameWrap);
    summary.appendChild(typeWrap);

    const detail = document.createElement('div');
    detail.className = 'internet-detail-grid';
    [
        ['proveedor', 'Proveedor', 'Sin registrar'],
        ['velocidad', 'Velocidad', 'Sin registrar'],
        ['costo', 'Costo', 'Sin registrar'],
    ].forEach(([field, label, fallback]) => {
        const wrap = document.createElement('div');
        wrap.className = 'internet-field';
        const labelEl = document.createElement('span');
        labelEl.textContent = label;
        wrap.appendChild(labelEl);
        wrap.appendChild(crearCampoInternetLista(fieldName(field), values[field], fallback));
        detail.appendChild(wrap);
    });

    row.appendChild(remove);
    row.appendChild(summary);
    row.appendChild(detail);
    list.appendChild(row);
    actualizarContadorTarjeta(card);
}

function confirmarAgregarInternet(button){
    const panel = button ? button.closest('[data-internet-add-panel]') : null;
    const card = panel ? panel.closest('.infra-card') : null;
    if(!panel || !card) return;

    const values = {};
    panel.querySelectorAll('[data-internet-add]').forEach(field => {
        values[field.dataset.internetAdd] = (field.value || '').trim();
    });
    const tieneDatos = ['nombre', 'proveedor', 'velocidad', 'costo'].some(key => values[key]);
    if(!tieneDatos){
        const first = panel.querySelector('[data-internet-add="nombre"]');
        if(first) first.focus();
        return;
    }
    if(!values.nombre) values.nombre = values.proveedor ? `Enlace ${values.proveedor}` : 'Enlace';
    if(!values.tipo) values.tipo = 'Fibra';
    crearFilaInternetListado(card, values);
    cerrarPanelAgregarInternet(button);
}

function agregarFilaInfra(button, section){
    const card = button ? button.closest('.infra-card') : null;
    const config = infraConfig && infraConfig[section];
    const rowConfig = infraInlineRows[section];
    const collection = config && config.coleccion;
    const list = card ? card.querySelector('[data-resource-list]') : null;
    if(!card || !card.classList.contains('is-editing') || !collection || !rowConfig || !list) return;

    list.querySelectorAll('.empty-compact, .resource-more').forEach(item => item.remove());
    const index = `new_${Date.now()}_${infraItemSequence++}`;
    const fieldName = field => `${collection.name}[${index}][${field}]`;
    const fallback = field => rowConfig.fallback[field] || 'Sin registrar';

    const row = document.createElement('div');
    row.className = 'resource-row';
    row.dataset.collectionRow = '';

    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'inline-delete-row';
    remove.title = 'Eliminar registro';
    remove.setAttribute('aria-label', 'Eliminar registro');
    remove.innerHTML = '<i class="fas fa-trash"></i>';
    remove.addEventListener('click', () => eliminarFilaInfra(remove));

    if(section === 'internet'){
        row.classList.add('internet-row');

        const summary = document.createElement('div');
        summary.className = 'internet-summary';
        const nameWrap = document.createElement('div');
        nameWrap.className = 'internet-name';
        nameWrap.innerHTML = '<span>Enlace</span>';
        nameWrap.appendChild(crearCampoVisibleInfra('b', fieldName('nombre'), fallback('nombre')));

        const typeWrap = document.createElement('div');
        typeWrap.className = 'internet-kind-field';
        typeWrap.innerHTML = '<span>Tipo</span>';
        typeWrap.appendChild(crearCampoVisibleInfra('b', fieldName('tipo'), fallback('tipo')));
        summary.appendChild(nameWrap);
        summary.appendChild(typeWrap);

        const detail = document.createElement('div');
        detail.className = 'internet-detail-grid';
        [
            ['proveedor', 'Proveedor'],
            ['velocidad', 'Velocidad'],
            ['costo', 'Costo'],
        ].forEach(([field, label]) => {
            const wrap = document.createElement('div');
            wrap.className = 'internet-field';
            const labelEl = document.createElement('span');
            labelEl.textContent = label;
            wrap.appendChild(labelEl);
            wrap.appendChild(crearCampoVisibleInfra('b', fieldName(field), fallback(field)));
            detail.appendChild(wrap);
        });

        row.appendChild(remove);
        row.appendChild(summary);
        row.appendChild(detail);
        list.appendChild(row);
        actualizarContadorTarjeta(card);
        nameWrap.querySelector('[data-inline-field]')?.focus({preventScroll: true});
        return;
    }

    const main = document.createElement('div');
    main.className = 'resource-main';
    const title = crearCampoVisibleInfra('b', fieldName(rowConfig.title), fallback(rowConfig.title));
    const badge = crearCampoVisibleInfra('span', fieldName(rowConfig.badge), fallback(rowConfig.badge));
    main.appendChild(title);
    main.appendChild(badge);

    const meta = document.createElement('div');
    meta.className = 'resource-meta';
    rowConfig.meta.forEach(field => {
        meta.appendChild(crearCampoVisibleInfra('span', fieldName(field), fallback(field), 'meta-part'));
    });

    row.appendChild(remove);
    row.appendChild(main);
    row.appendChild(meta);
    list.appendChild(row);
    actualizarContadorTarjeta(card);
    title.focus({preventScroll: true});
}

function eliminarFilaInfra(button){
    const card = button ? button.closest('.infra-card') : null;
    const row = button ? button.closest('[data-collection-row]') : null;
    if(!card || !row) return;
    row.remove();

    const list = card.querySelector('[data-resource-list]');
    if(list && !list.querySelector('[data-collection-row]')){
        const empty = document.createElement('div');
        empty.className = 'empty-compact';
        empty.textContent = infraEmptyMessages[card.dataset.inlineSection] || 'Sin registros.';
        list.appendChild(empty);
    }
    actualizarContadorTarjeta(card);
}

function actualizarConteoRevisionPc(control){
    const card = control ? control.closest('.infra-card') : null;
    const counter = card ? card.querySelector('[data-pc-change-count]') : null;
    if(!card || !counter) return;
    counter.textContent = String(Array.from(card.querySelectorAll('[data-pc-user-row]')).filter(row => {
        if(!filaPcCuenta(row)) return false;
        const select = row.querySelector('.pc-review-select');
        return select && select.value === 'cambio';
    }).length);
    recalcularSumasPcInforme(card);
}

function recalcularSumasPcInforme(card){
    if(!card) return;
    let tNb = 0, tComp = 0, rNb = 0, rComp = 0;
    Array.from(card.querySelectorAll('[data-pc-user-row]')).forEach(row => {
        if(!filaPcCuenta(row)) return;
        const status = row.querySelector('.pc-status');
        const conPc = status && status.classList.contains('yes');
        const sel = row.querySelector('.pc-type-select');
        const badge = row.querySelector('.pc-type-badge');
        const tipoTxt = (sel ? sel.value : (badge ? badge.textContent : '')) || '';
        const esNb = /note|laptop/i.test(tipoTxt);
        const rev = row.querySelector('.pc-review-select');
        const cambio = rev && rev.value === 'cambio';
        if(conPc){ if(esNb) tNb++; else tComp++; }
        if(cambio){ if(esNb) rNb++; else rComp++; }
    });
    const set = (k, v) => { const el = card.querySelector('[data-pc-sum="' + k + '"]'); if(el) el.value = String(v); };
    set('total_notebook', tNb);
    set('total_computador', tComp);
    set('renovar_notebook', rNb);
    set('renovar_computador', rComp);
}

/* Al marcar presencia se pinta la fila y se recuenta lo no encontrado. */
function marcarPresenciaPc(checkbox){
    const fila = checkbox ? checkbox.closest('tr') : null;
    const card = checkbox ? checkbox.closest('.infra-card') : null;
    if(!fila || !card) return;
    fila.classList.toggle('pc-no-encontrado', !checkbox.checked);
    const marca = fila.querySelector('[data-pc-presencia]');
    if(marca){
        marca.textContent = checkbox.checked ? 'Sí' : 'No';
        marca.classList.toggle('yes', checkbox.checked);
        marca.classList.toggle('no', !checkbox.checked);
    }
    const contador = card.querySelector('[data-pc-missing-count]');
    if(contador){
        const faltan = card.querySelectorAll('input[name="equipo_presente[]"]:not(:checked)').length;
        contador.textContent = String(faltan);
        contador.classList.toggle('bad', faltan > 0);
    }
}

function filaPcCuenta(row){
    if(!row) return false;
    // Las filas que son solo inventario (equipo sin usuario) no cuentan usuarios.
    if(row.dataset.inventario === '1') return false;
    if(row.dataset.manual !== '1') return true;
    const nameInput = row.querySelector('input[name="pc_extra_nombre[]"]');
    const nameText = nameInput ? nameInput.value : (row.querySelector('.pc-user-name')?.textContent || '');
    return nameText.trim() !== '';
}

function actualizarConteosPcSucursal(control){
    const card = control ? control.closest('.infra-card') : null;
    if(!card) return;
    const rows = Array.from(card.querySelectorAll('[data-pc-user-row]'));
    rows.forEach((row, index) => {
        const numberCell = row.querySelector('td:first-child');
        if(numberCell) numberCell.textContent = String(index + 1);
    });
    /* Esta tarjeta cuenta PC: el número del título son los equipos del listado. */
    const totalLabel = card.querySelector('[data-pc-user-total-label]');
    if(totalLabel) totalLabel.textContent = rows.length + ' PC';
    actualizarConteoRevisionPc(card.querySelector('.pc-review-select') || card);
}

/* Los usuarios sacados del listado quedan como chip con "Restaurar":
   sacar a alguien por error tiene que poder deshacerse. */
function refrescarBloquePcOcultos(card){
    if(!card) return;
    const bloque = card.querySelector('[data-pc-hidden-users]');
    if(!bloque) return;
    const total = bloque.querySelectorAll('[data-pc-hidden-rut], [data-pc-hidden-equipo]').length;
    const contador = bloque.querySelector('[data-pc-hidden-count]');
    if(contador) contador.textContent = String(total);
    bloque.classList.toggle('vacio', total === 0);
}

function quitarUsuarioPcSucursal(button, rut){
    const card = button ? button.closest('.infra-card') : null;
    const row = button ? button.closest('[data-pc-user-row]') : null;
    if(!card || !row) return;
    if(row.dataset.manual !== '1' && rut){
        const holder = card.querySelector('[data-pc-exclusions]');
        if(holder){
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'pc_excluir[]';
            input.value = rut;
            holder.appendChild(input);
        }
        const chips = card.querySelector('[data-pc-hidden-chips]');
        if(chips && !chips.querySelector('[data-pc-hidden-rut="' + rut.replace(/"/g, '\\"') + '"]')){
            const nombreCelda = row.querySelector('.pc-user-name');
            const chip = document.createElement('span');
            chip.className = 'pc-hidden-chip';
            chip.dataset.pcHiddenRut = rut;
            const nombre = document.createElement('span');
            nombre.textContent = nombreCelda ? nombreCelda.textContent : rut;
            const boton = document.createElement('button');
            boton.type = 'button';
            boton.title = 'Volver a mostrar en el listado';
            boton.innerHTML = '<i class="fas fa-rotate-left"></i> Restaurar';
            boton.addEventListener('click', function(){ restaurarUsuarioPcOculto(boton); });
            chip.appendChild(nombre);
            chip.appendChild(boton);
            chips.appendChild(chip);
        }
        refrescarBloquePcOcultos(card);
    }
    row.remove();
    actualizarConteosPcSucursal(card.querySelector('.pc-review-select') || card);
}

/* Sacar un PC del listado: deja de contar y queda como chip para devolverlo. */
function quitarEquipoPcSucursal(button, idEquipo){
    const card = button ? button.closest('.infra-card') : null;
    const fila = button ? button.closest('[data-pc-user-row]') : null;
    if(!card || !fila || !idEquipo) return;
    const holder = card.querySelector('[data-pc-exclusions]');
    if(holder){
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'equipo_excluir[]';
        input.value = idEquipo;
        holder.appendChild(input);
    }
    const chips = card.querySelector('[data-pc-hidden-chips]');
    if(chips && !chips.querySelector('[data-pc-hidden-equipo="' + idEquipo + '"]')){
        const nombre = fila.querySelector('.pc-equipo-nombre') || fila.querySelector('.pc-user-name');
        const chip = document.createElement('span');
        chip.className = 'pc-hidden-chip';
        chip.dataset.pcHiddenEquipo = idEquipo;
        const texto = document.createElement('span');
        texto.textContent = nombre ? nombre.textContent : idEquipo;
        const boton = document.createElement('button');
        boton.type = 'button';
        boton.title = 'Volver a mostrar en el listado';
        boton.innerHTML = '<i class="fas fa-rotate-left"></i> Restaurar';
        boton.addEventListener('click', function(){ restaurarEquipoPcOculto(boton); });
        chip.appendChild(texto);
        chip.appendChild(boton);
        chips.appendChild(chip);
    }
    refrescarBloquePcOcultos(card);
    fila.remove();
    actualizarConteosPcSucursal(card.querySelector('.pc-review-select') || card);
}

function restaurarEquipoPcOculto(button){
    const card = button ? button.closest('.infra-card') : null;
    const chip = button ? button.closest('[data-pc-hidden-equipo]') : null;
    if(!card || !chip) return;
    const id = chip.dataset.pcHiddenEquipo || '';
    const holder = card.querySelector('[data-pc-exclusions]');
    if(holder && id){
        holder.querySelectorAll('input[name="equipo_excluir[]"]').forEach(function(input){
            if(input.value === id) input.remove();
        });
    }
    chip.remove();
    refrescarBloquePcOcultos(card);
}

function restaurarUsuarioPcOculto(button){
    const card = button ? button.closest('.infra-card') : null;
    const chip = button ? button.closest('[data-pc-hidden-rut]') : null;
    if(!card || !chip) return;
    const rut = chip.dataset.pcHiddenRut || '';
    const holder = card.querySelector('[data-pc-exclusions]');
    if(holder && rut){
        holder.querySelectorAll('input[name="pc_excluir[]"]').forEach(function(input){
            if(input.value === rut) input.remove();
        });
    }
    chip.remove();
    refrescarBloquePcOcultos(card);
}

function agregarUsuarioPcSucursal(button){
    const card = button ? button.closest('.infra-card') : null;
    const tbody = card ? card.querySelector('.pc-list-scroll tbody') : null;
    if(!card || !tbody) return;
    if(!card.classList.contains('is-reviewing')) return;

    const filter = card.querySelector('.pc-user-filter input');
    if(filter && filter.value.trim() !== ''){
        filter.value = '';
        filtrarUsuariosSucursal(filter);
    }

    const emptyState = tbody.querySelector('[data-pc-empty-state]');
    if(emptyState) emptyState.remove();

    const id = 'extra_' + Date.now().toString(36) + Math.random().toString(36).slice(2, 7);
    const row = document.createElement('tr');
    row.dataset.pcUserRow = '';
    row.dataset.manual = '1';
    row.dataset.search = 'pc computador manual';
    row.innerHTML = `
        <td></td>
        <td><span class="pc-equipo-nombre">&mdash;</span></td>
        <td>
            <input class="pc-manual-name-input" type="text" placeholder="Nombre usuario" aria-label="Nombre de usuario manual" oninput="actualizarUsuarioManualPc(this)" onkeydown="if(event.key === 'Enter'){event.preventDefault(); this.blur();}">
            <input type="hidden" name="pc_extra_id[]" value="${id}">
            <input type="hidden" name="pc_extra_nombre[]" value="">
            <input type="hidden" name="pc_extra_cargo[]" value="">
        </td>
        <td><span class="pc-status yes">S&iacute;</span></td>
        <td class="pc-manual-type">
            <span class="pc-type-badge">PC</span>
            <select class="pc-type-select" name="pc_extra_tipo[]" aria-label="Tipo de equipo manual" onchange="actualizarTipoManualPc(this)">
                <option value="computador" selected>PC</option>
                <option value="notebook">Notebook</option>
            </select>
        </td>
        <td>
            <select class="pc-review-select" name="pc_extra_revision[]" data-initial-value="sin_revisar" aria-label="Revisi&oacute;n de usuario manual" onchange="actualizarConteoRevisionPc(this)">
                <option value="sin_revisar" selected>Sin revisar</option>
                <option value="sin_cambio">Sin cambio</option>
                <option value="mantencion">Mantenci&oacute;n</option>
                <option value="cambio">Cambio</option>
            </select>
        </td>
        <td><button type="button" class="pc-remove-user" onclick="quitarUsuarioPcSucursal(this, '')" title="Sacar del listado" aria-label="Sacar del listado"><i class="fas fa-xmark"></i></button></td>
    `;
    const empty = tbody.querySelector('[data-pc-search-empty]');
    if(empty) tbody.insertBefore(row, empty);
    else tbody.appendChild(row);
    actualizarConteosPcSucursal(card.querySelector('.pc-review-select') || card);
    const input = row.querySelector('.pc-manual-name-input');
    if(input) input.focus();
}

function actualizarUsuarioManualPc(input){
    const row = input ? input.closest('[data-pc-user-row]') : null;
    if(!row) return;
    const value = input.value.trim();
    const hiddenName = row.querySelector('input[name="pc_extra_nombre[]"]');
    if(hiddenName) hiddenName.value = value;
    const typeSelect = row.querySelector('.pc-type-select');
    const typeText = typeSelect && typeSelect.value === 'notebook' ? 'notebook' : 'pc computador';
    row.dataset.search = value + ' ' + typeText + ' manual';
    actualizarConteosPcSucursal(input);
}

function actualizarTipoManualPc(select){
    const row = select ? select.closest('[data-pc-user-row]') : null;
    if(!row) return;
    const badge = row.querySelector('.pc-type-badge');
    if(badge) badge.textContent = select.value === 'notebook' ? 'Notebook' : 'PC';
    const nameInput = row.querySelector('.pc-manual-name-input');
    if(nameInput) {
        actualizarUsuarioManualPc(nameInput);
        return;
    }
    const hiddenName = row.querySelector('input[name="pc_extra_nombre[]"]');
    const nameText = hiddenName ? hiddenName.value : (row.querySelector('.pc-user-name')?.textContent || '');
    const typeText = select.value === 'notebook' ? 'notebook' : 'pc computador';
    row.dataset.search = nameText + ' ' + typeText + ' manual';
}

function filtrarUsuariosSucursal(input){
    const form = input ? input.closest('[data-pc-review-form]') : null;
    const list = form ? form.querySelector('.pc-list-scroll') : null;
    if(!form || !list) return;

    const query = normalizarBusqueda(input.value);
    // El separador de "PC sin usuario" no tiene sentido mientras se busca.
    form.querySelectorAll('[data-pc-separador]').forEach(sep => {
        sep.style.display = query === '' ? '' : 'none';
    });
    let visibles = 0;
    form.querySelectorAll('[data-pc-user-row]').forEach(row => {
        const coincide = query === '' || normalizarBusqueda(row.dataset.search || '').includes(query);
        row.style.display = coincide ? '' : 'none';
        if(coincide) visibles++;
    });

    const empty = form.querySelector('[data-pc-search-empty]');
    if(empty) empty.style.display = query !== '' && visibles === 0 ? '' : 'none';
    list.scrollTop = 0;
}

/* --- Editar un PC en una ventana encima, sin salir de la sucursal. Se abre el
       maestro de equipos incrustado; al guardar o cerrar, la ventana se cierra
       y la vista se refresca con los datos nuevos. --- */
let equipoGuardadoEnVentana = false;

function abrirVentanaEquipo(mac, nombre){
    if(!mac) return;
    abrirVentanaMaestro('equipos.php?embed=1&editar=' + encodeURIComponent(mac), 'Editar ' + (nombre || 'PC'), 'fa-desktop');
}

/* El maestro de impresoras, con esa impresora cargada. */
function abrirVentanaImpresora(id, nombre){
    if(!id) return;
    abrirVentanaMaestro('impresoras.php?embed=1&editar=' + encodeURIComponent(id), 'Editar ' + (nombre || 'impresora'), 'fa-print');
}

/* El maestro de cámaras, acotado a esta sucursal. */
function abrirVentanaCamaras(){
    const suc = <?= json_encode($nombreSucursal, JSON_UNESCAPED_UNICODE) ?>;
    abrirVentanaMaestro('camaras.php?embed=1&sucursal=' + encodeURIComponent(suc), 'Maestro de cámaras', 'fa-video');
}

function abrirVentanaMaestro(url, titulo, icono){
    const ventana = document.getElementById('ventanaEquipo');
    const marco = document.getElementById('ventanaEquipoMarco');
    if(!ventana || !marco) return;
    equipoGuardadoEnVentana = false;
    const rotulo = document.getElementById('ventanaEquipoTitulo');
    if(rotulo) rotulo.textContent = titulo;
    const ico = ventana.querySelector('.ventana-equipo-head i');
    if(ico) ico.className = 'fas ' + (icono || 'fa-desktop');
    ventana.classList.add('abierta');
    ventana.classList.add('cargando');
    ventana.classList.toggle('ancha', url.indexOf('camaras.php') === 0);
    document.body.style.overflow = 'hidden';
    /* El aviso de carga se quita cuando el maestro terminó de dibujarse. */
    marco.addEventListener('load', () => ventana.classList.remove('cargando'), {once: true});
    marco.src = url;
}

function cerrarVentanaEquipoInfra(){
    const ventana = document.getElementById('ventanaEquipo');
    const marco = document.getElementById('ventanaEquipoMarco');
    if(!ventana) return;
    ventana.classList.remove('abierta');
    document.body.style.overflow = '';
    if(marco) marco.src = 'about:blank';
    /* Si se guardó algo, se recarga para que el listado muestre lo nuevo. */
    if(equipoGuardadoEnVentana) window.location.reload();
}

window.addEventListener('message', evento => {
    if(evento.origin !== window.location.origin) return;
    const dato = evento.data || {};
    const guardados = ['equipo-guardado', 'camara-guardada', 'impresora-guardada'];
    const cierres = ['equipo-cerrar', 'camara-cerrar', 'impresora-cerrar'];
    if(guardados.includes(dato.tipo)){ equipoGuardadoEnVentana = true; cerrarVentanaEquipoInfra(); }
    else if(cierres.includes(dato.tipo)){ cerrarVentanaEquipoInfra(); }
});

/* La tarjeta de PC está siempre editable: el botón solo guarda. */
function guardarRevisionPc(button){
    const card = button ? button.closest('.infra-card') : null;
    const form = card ? card.querySelector('[data-pc-review-form]') : null;
    if(!card || !form) return;
    button.disabled = true;
    button.innerHTML = '<i class="fas fa-spinner fa-spin"></i><span>Guardando</span>';
    form.requestSubmit();
}

/* Como la vista no se cierra, cancelar es volver a lo guardado. */
function cancelarRevisionPc(button){
    const card = button ? button.closest('.infra-card') : null;
    if(card){
        const cambios = card.querySelectorAll('.pc-review-select, .pc-report-editor');
        let tocado = card.querySelector('.pc-presente input:checked') !== null;
        cambios.forEach(control => {
            if(control.value !== (control.dataset.initialValue || (control.tagName === 'SELECT' ? 'sin_revisar' : ''))) tocado = true;
        });
        if(tocado && !confirm('¿Descartar los cambios sin guardar de este listado?')) return;
    }
    window.location.reload();
}

function cerrarTarjetaInfra(card){
    if(!card) return;
    if(typeof card._inlineBodySnapshot === 'string'){
        const body = card.querySelector('.infra-body');
        if(body) body.innerHTML = card._inlineBodySnapshot;
    }

    const counter = card.querySelector('.infra-count');
    if(counter && typeof card._inlineCountSnapshot === 'string') counter.textContent = card._inlineCountSnapshot;
    card.classList.remove('is-editing');
    card.classList.remove('is-adding-internet');
    card.removeAttribute('data-inline-section');

    const button = card.querySelector('.infra-edit');
    if(button){
        button.disabled = false;
        // Vuelve al texto que tenía la tarjeta (Agregar o Editar según el caso).
        button.innerHTML = (typeof card._botonSnapshot === 'string')
            ? card._botonSnapshot
            : '<i class="fas fa-pen"></i><span>Editar</span>';
    }
    delete card._inlineBodySnapshot;
    delete card._inlineCountSnapshot;
    delete card._botonSnapshot;
}

/* Edición en la propia tarjeta con la misma planilla del maestro: no se abre
   ninguna ventana, la tabla se vuelve editable donde está. */
function editarPlanillaInfra(button, section){
    const card = button ? button.closest('.infra-card') : null;
    const form = card ? card.querySelector('[data-infra-inline-form]') : null;
    const destino = form ? form.querySelector('[data-planilla]') : null;
    if(!card || !form || !destino || !infraConfig[section]) return;

    if(card.classList.contains('is-editing')){
        button.disabled = true;
        button.innerHTML = '<i class="fas fa-spinner fa-spin"></i><span>Guardando</span>';
        form.requestSubmit();
        return;
    }

    <?php /* La tarjeta de PC queda editable siempre, no se cierra al abrir otra. */ ?>
    document.querySelectorAll('.infra-card.is-editing').forEach(otra => cerrarTarjetaInfra(otra));
    const body = card.querySelector('.infra-body');
    const counter = card.querySelector('.infra-count');
    card._inlineBodySnapshot = body ? body.innerHTML : '';
    card._inlineCountSnapshot = counter ? counter.textContent : '';
    card._botonSnapshot = button.innerHTML;
    card.classList.add('is-editing');

    maestroSection = section;
    maestroColumnasPropias = {};
    const cols = maestroColecciones(infraConfig[section]).filter(c => c.campos && c.campos.length);
    let html = '';
    cols.forEach(col => {
        maestroColumnasPropias[col.name] = Object.keys(col.columnasPropias || {}).map(id => ({
            id: id, nombre: col.columnasPropias[id]
        }));
        const items = col.items || [];
        maestroItemSeq[col.name] = items.length;
        const botonColumna = col.columnasKey
            ? `<button type="button" class="maestro-col-add" onclick="maestroAgregarColumna('${maestroEsc(col.name)}')"><i class="fas fa-plus"></i> Columna</button>`
            : '';
        if(cols.length > 1 || botonColumna) html += `<p class="maestro-section-title">${maestroEsc(cols.length > 1 ? (col.label || '') : '')}${botonColumna}</p>`;
        html += `<div class="maestro-tabla" data-items="${maestroEsc(col.name)}">`
            + maestroCabeceraHtml(col)
            + items.map((it, i) => maestroItemHtml(col, i, it)).join('')
            + `</div>`
            + `<button type="button" class="maestro-add-enlace" onclick="maestroAgregarItem('${maestroEsc(col.name)}')"><i class="fas fa-plus"></i> Agregar</button>`;
    });
    destino.innerHTML = html;
    maestroAjustarFilas();
    /* El botón dice "Agregar": deja una línea lista para escribir, así no hay
       que pulsar "+ Agregar" para la primera. Cuando la sección trae varias
       planillas (equipos de red, puntos de red y eléctricos) todas quedan
       abiertas: la primera con una línea nueva y las demás con una línea solo
       si están vacías, para no acumular filas en blanco sobre lo ya guardado. */
    cols.forEach((col, i) => {
        const tabla = destino.querySelector('[data-items="' + col.name + '"]');
        const tieneFilas = !!(tabla && tabla.querySelector('.maestro-fila'));
        if (i === 0 || !tieneFilas) maestroAgregarItem(col.name);
    });
    /* El cursor queda en la primera planilla, que es donde se está agregando. */
    const tablaPrimera = cols.length ? destino.querySelector('[data-items="' + cols[0].name + '"]') : null;
    const filaNueva = tablaPrimera ? tablaPrimera.querySelector('.maestro-fila:last-child') : null;
    const foco = filaNueva ? filaNueva.querySelector('input, select') : null;
    if (foco) foco.focus();
    button.innerHTML = '<i class="fas fa-save"></i><span>Guardar</span>';
}

function editarTarjetaInfra(button, section){
    const card = button ? button.closest('.infra-card') : null;
    const form = card ? card.querySelector('[data-infra-inline-form]') : null;
    const fields = form ? form.querySelector('.infra-inline-fields') : null;
    if(!card || !form || !fields || !infraConfig[section]) return;

    if(card.classList.contains('is-editing')){
        fields.innerHTML = '';
        card.querySelectorAll('[data-inline-field]').forEach(field => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = field.dataset.inlineField;
            input.value = valorCampoInline(field);
            fields.appendChild(input);
        });
        button.disabled = true;
        button.innerHTML = '<i class="fas fa-spinner fa-spin"></i><span>Guardando</span>';
        form.requestSubmit();
        return;
    }

    document.querySelectorAll('.infra-card.is-editing').forEach(otherCard => cerrarTarjetaInfra(otherCard));
    const body = card.querySelector('.infra-body');
    const counter = card.querySelector('.infra-count');
    card._inlineBodySnapshot = body ? body.innerHTML : '';
    card._inlineCountSnapshot = counter ? counter.textContent : '';
    card._botonSnapshot = button.innerHTML;
    card.dataset.inlineSection = section;
    card.classList.add('is-editing');
    card.querySelectorAll('[data-inline-field]').forEach(activarCampoInline);
    button.innerHTML = '<i class="fas fa-save"></i><span>Guardar</span>';
}

function cancelarTarjetaInfra(button){
    cerrarTarjetaInfra(button ? button.closest('.infra-card') : null);
}

document.querySelectorAll('[data-branch-search]').forEach(configurarBuscadorSucursal);
document.addEventListener('click', e => {
    if(!e.target.closest('[data-branch-search]')){
        document.querySelectorAll('.branch-results').forEach(r => r.style.display = 'none');
    }
});
document.addEventListener('keydown', e => {
    if(e.key === 'Escape') {
        const ventanaEq = document.getElementById('ventanaEquipo');
        if(ventanaEq && ventanaEq.classList.contains('abierta')){ cerrarVentanaEquipoInfra(); return; }
        document.querySelectorAll('.infra-card.is-editing').forEach(card => cerrarTarjetaInfra(card));
        const maestroModal = document.getElementById('maestroModal');
        if(maestroModal && maestroModal.classList.contains('is-open')) cerrarMaestro();
    }
});
</script>
</body>
</html>
