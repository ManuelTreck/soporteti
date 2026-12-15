<?php
/*
   Lee los CSV del tenant y devuelve lo que traen, en JSON. No guarda nada:
   quien decide qué se guarda es compras.php.

   POST multipart:
     archivo  -> el CSV o el Excel
     tipo     -> "usuarios"  (export de usuarios del tenant)
                 "productos" (suscripciones del tenant)
                 "factura"   (detalle que manda el proveedor)
     proveedor-> solo para tipo=factura
*/
require 'conexion.php';
require 'auth.php';
require_once 'licencias_ms_lib.php';

header('Content-Type: application/json; charset=UTF-8');

function responderLicMs(array $datos, int $codigo = 200): void {
    http_response_code($codigo);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!function_exists('esAdmin') || !esAdmin()) {
    responderLicMs(['ok' => false, 'error' => 'Necesitas permisos de administrador.'], 403);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    responderLicMs(['ok' => false, 'error' => 'Método no permitido.'], 405);
}

$tipo = (string)($_POST['tipo'] ?? 'usuarios');
if (!in_array($tipo, ['usuarios', 'productos', 'factura', 'auto'], true)) $tipo = 'usuarios';
$archivo = $_FILES['archivo'] ?? null;

if (!$archivo || (int)($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$archivo['tmp_name'])) {
    responderLicMs(['ok' => false, 'error' => 'No llegó el archivo.'], 400);
}
$nombreArchivo = (string)($archivo['name'] ?? '');
$ext = strtolower(pathinfo($nombreArchivo, PATHINFO_EXTENSION));
/* Los exportes del tenant son CSV; el detalle del proveedor llega en Excel. */
/* Con tipo=auto todavia no se sabe que archivo es, asi que entran todas. */
/* El tenant a veces se baja en Excel (o el CSV se guarda como Excel al abrirlo): también vale. */
$permitidas = in_array($tipo, ['factura', 'auto'], true) ? ['csv', 'txt', 'xlsx', 'xlsm', 'pdf'] : ['csv', 'txt', 'xlsx', 'xlsm'];
if (!in_array($ext, $permitidas, true)) {
    responderLicMs(['ok' => false, 'error' => in_array($tipo, ['factura', 'auto'], true)
        ? 'Tiene que ser un PDF, un Excel o un CSV.' : 'Tiene que ser un CSV o un Excel.'], 400);
}
if ((int)($archivo['size'] ?? 0) > 15 * 1024 * 1024) {
    responderLicMs(['ok' => false, 'error' => 'El archivo pesa más de 15 MB.'], 400);
}

$temporal = tempnam(sys_get_temp_dir(), 'lic_') . '.' . $ext;
if (!@copy((string)$archivo['tmp_name'], $temporal)) {
    responderLicMs(['ok' => false, 'error' => 'No se pudo leer el archivo subido.'], 500);
}
$hash = sha1_file($temporal) ?: '';
$csv = leerPlanillaLicenciasMs($temporal, $nombreArchivo);
@unlink($temporal);

if (!$csv['ok']) {
    responderLicMs(['ok' => false, 'error' => $csv['error']], 422);
}
if (!$csv['filas']) {
    responderLicMs(['ok' => false, 'error' => 'El CSV no trae filas de datos.'], 422);
}

asegurarTablasLicenciasMs($pdo);

/* ---------- Solo reconocer que archivo es ----------
   Lo usa el recuadro donde se sueltan todos los archivos del mes juntos: por
   cada uno pregunta que es, y despues la pantalla los manda al paso que les
   toca en el orden correcto. Aca no se guarda nada. */
if ($tipo === 'auto') {
    $que = queArchivoEsLicenciasMs($csv, $ext);

    /* Una linea corta que diga que se vio adentro, para poder revisarlo antes
       de guardar. */
    $resumen = '';
    /* Datos sueltos de la factura. Sirven para juntar los dos archivos de un
       mismo proveedor: el PDF de Claro trae el numero, la fecha y el total pero
       ningun detalle, y el Excel trae el detalle. Se cruzan por el numero. */
    $datosFactura = ['proveedor' => '', 'numero' => '', 'fecha' => '', 'lineas' => 0,
                     'total_lineas' => 0.0, 'total_declarado' => 0.0];
    if ($que === 'usuarios') {
        $resumen = count($csv['filas']) . ' persona(s)';
    } elseif ($que === 'productos') {
        $susc = resolverProductosLicenciasMs($pdo, $csv['filas'], $csv['encabezados']);
        $compradas = 0;
        foreach ($susc['suscripciones'] as $s) $compradas += (int)$s['compradas'];
        $resumen = count($susc['suscripciones']) . ' suscripcion(es), ' . $compradas . ' licencias compradas';
    } elseif ($que === 'factura') {
        $prov = trim((string)($csv['proveedor'] ?? ''));
        if ($prov === '') {
            $texto = '';
            foreach ($csv['filas'] as $fl) foreach ($fl as $cl) if (is_string($cl)) $texto .= ' ' . $cl;
            $prov = proveedorDeFacturaLicenciasMs($texto);
        }
        $det = resolverFacturaProveedorLicenciasMs($pdo, $csv['filas'], $csv['encabezados'], $prov);
        $suma = 0.0;
        foreach ($det['lineas'] as $l) $suma += (float)$l['valor_total'];
        $num = (string)($csv['factura_numero'] ?? '');
        if ($num === '' && count($det['facturas']) === 1) $num = (string)array_key_first($det['facturas']);
        $datosFactura = [
            'proveedor' => $prov,
            'numero' => $num,
            'fecha' => (string)($csv['factura_fecha'] ?? ''),
            'lineas' => count($det['lineas']),
            'total_lineas' => $suma,
            'total_declarado' => (float)($csv['total_declarado'] ?? 0),
        ];
        $resumen = ($prov !== '' ? $prov : 'proveedor sin reconocer')
                 . ($num !== '' ? ' N° ' . $num : '')
                 . ' · ' . count($det['lineas']) . ' linea(s) de licencias'
                 . ($suma > 0 ? ' · $' . number_format($suma, 0, ',', '.') : '');
    } elseif ($que === 'centros') {
        $filasCentros = filasCentrosLicenciasMs($csv);
        $distintos = [];
        foreach ($filasCentros as $fc) $distintos[$fc['centro_costo']] = true;
        $resumen = count($filasCentros) . ' persona(s) con centro de costo, '
                 . count($distintos) . ' centro(s) distintos';
        if (!$filasCentros) $resumen = 'no se encontro la columna del correo o la del centro de costo';
    } elseif ($que === 'export') {
        $resumen = 'lo genero este mismo sistema: no hay que volver a subirlo';
    }

    responderLicMs([
        'ok' => true,
        'que' => $que,
        'resumen' => $resumen,
        'factura' => $datosFactura,
        'centros' => $que === 'centros' ? ($filasCentros ?? []) : [],
        'filas' => count($csv['filas']),
        'encabezados' => array_slice(array_column($csv['encabezados'], 'titulo'), 0, 8),
    ]);
}

/* ---------- Detalle de la factura del proveedor ---------- */
if ($tipo === 'factura') {
    $proveedor = trim((string)($_POST['proveedor'] ?? ''));
    /* Si la pantalla no mandó proveedor, se usa el que reconoció el propio
       documento por el RUT o el nombre del emisor. */
    if ($proveedor === '') $proveedor = trim((string)($csv['proveedor'] ?? ''));
    /* Una planilla no trae el emisor en ninguna cabecera —el detalle de Claro
       son puras filas de servicios—, asi que se busca en el texto de las filas.
       Es una ayuda, no la verdad: la ventana lo muestra para confirmarlo. */
    if ($proveedor === '') {
        $texto = '';
        foreach ($csv['filas'] as $filaTxt) {
            foreach ($filaTxt as $celda) if (is_string($celda)) $texto .= ' ' . $celda;
        }
        $proveedor = proveedorDeFacturaLicenciasMs($texto);
    }
    $resuelto = resolverFacturaProveedorLicenciasMs($pdo, $csv['filas'], $csv['encabezados'], $proveedor);

    if (!$resuelto['lineas']) {
        responderLicMs([
            'ok' => false,
            'error' => 'No se reconoció ninguna línea de licencias en el archivo. Revisa que sea el detalle del proveedor.',
            'encabezados' => $csv['encabezados'],
            'ignoradas' => $resuelto['ignoradas'],
        ], 422);
    }

    $totalLic = 0.0;
    foreach ($resuelto['lineas'] as $l) $totalLic += (float)$l['valor_total'];
    $totalOtros = 0.0;
    foreach ($resuelto['ignoradas'] as $i) $totalOtros += (float)$i['monto'];

    /* Si el PDF trae su propio total y el detalle leído no le calza, no se
       cargan montos equivocados: se avisa. Es la misma comprobación que hace
       Starlink con "Cargos totales". */
    $totalDeclarado = (float)($csv['total_declarado'] ?? 0);
    $totalLeido = (float)($csv['total_lineas'] ?? 0);
    if ($totalDeclarado > 0 && isset($csv['cuadra']) && !$csv['cuadra']) {
        responderLicMs([
            'ok' => false,
            'error' => 'El detalle leído suma $' . number_format($totalLeido, 0, ',', '.')
                . ' pero la factura declara $' . number_format($totalDeclarado, 0, ',', '.')
                . '. El archivo no se leyó completo: revísalo o escribe los montos a mano.',
            'total_leido' => $totalLeido,
            'total_declarado' => $totalDeclarado,
            'lineas' => $resuelto['lineas'],
        ], 422);
    }

    responderLicMs([
        'ok' => true,
        'proveedor' => $proveedor,
        'lineas' => $resuelto['lineas'],
        'ignoradas' => $resuelto['ignoradas'],
        'facturas' => $resuelto['facturas'],
        'total_licencias' => $totalLic,
        'total_otros' => $totalOtros,
        'total_declarado' => $totalDeclarado,
        /* El numero: si el documento no lo dice en su cabecera, se toma el de la
           columna FACTURA, siempre que las lineas de licencias apunten todas a
           la misma. En el detalle de Claro vienen dos facturas en el mismo
           archivo —la de MPLS e internet y la de Microsoft— y solo la segunda
           deja lineas reconocidas, asi que no hay duda de cual es. */
        'factura_numero' => (string)($csv['factura_numero'] ?? '') !== ''
            ? (string)$csv['factura_numero']
            : (count($resuelto['facturas']) === 1 ? (string)array_key_first($resuelto['facturas']) : ''),
        'factura_fecha' => (string)($csv['factura_fecha'] ?? ''),
        'encabezados' => $csv['encabezados'],
    ]);
}

/* ---------- CSV de productos: quién vende qué ---------- */
if ($tipo === 'productos') {
    $resuelto = resolverProductosLicenciasMs($pdo, $csv['filas'], $csv['encabezados']);
    $catalogo = catalogoLicenciasMs($pdo);

    /* Resumen por tipo, que es lo que se muestra en pantalla. */
    $porTipo = [];
    foreach ($resuelto['suscripciones'] as $s) {
        $tipoId = $s['tipo_id'];
        $clave = $tipoId !== null ? (string)$tipoId : 'sin:' . $s['producto_crudo'];
        if (!isset($porTipo[$clave])) {
            $porTipo[$clave] = [
                'tipo_id' => $tipoId,
                'tipo' => $tipoId !== null ? ($catalogo['tipos'][$tipoId]['nombre'] ?? '') : $s['producto_crudo'],
                'facturable' => $tipoId !== null ? !empty($catalogo['tipos'][$tipoId]['facturable']) : true,
                'asignadas' => (int)$s['asignadas'],
                'proveedores' => [],
            ];
        }
        $prov = $s['proveedor'] !== '' ? $s['proveedor'] : ('Perfil sin nombre: ' . $s['perfil']);
        $porTipo[$clave]['proveedores'][$prov] = ($porTipo[$clave]['proveedores'][$prov] ?? 0) + (int)$s['compradas'];
    }
    $lista = [];
    foreach ($porTipo as $t) {
        $t['proveedores'] = array_map(
            function ($nombre, $cantidad) { return ['proveedor' => $nombre, 'compradas' => $cantidad]; },
            array_keys($t['proveedores']), array_values($t['proveedores'])
        );
        $lista[] = $t;
    }

    responderLicMs([
        'ok' => true,
        'hash' => $hash,
        'encabezados' => $csv['encabezados'],
        'suscripciones' => $resuelto['suscripciones'],
        'por_tipo' => $lista,
        'sin_tipo' => $resuelto['sin_tipo'],
        'perfiles' => $resuelto['perfiles'],
        'tipos' => array_values($catalogo['tipos']),
    ]);
}

/* ---------- CSV de usuarios ---------- */
$columnas = columnasCsvLicenciasMs($pdo, $csv['encabezados']);
if (($columnas['licencias'] ?? '') === '' || ($columnas['usuario'] ?? '') === '') {
    responderLicMs([
        'ok' => false,
        'error' => 'No se encontró la columna de usuario o la de licencias. Revisa que sea el export de usuarios del tenant.',
        'encabezados' => $csv['encabezados'],
    ], 422);
}

$resuelto = resolverLicenciasMs($pdo, $csv['filas'], $columnas);
$matriz = matrizLicenciasMs($resuelto['lineas'], $resuelto['catalogo']);

/* ¿Ya se importó este mismo CSV? */
$yaEsta = null;
if ($hash !== '') {
    $st = $pdo->prepare("SELECT id, periodo FROM licencias_ms_periodos WHERE hash_csv = ? LIMIT 1");
    $st->execute([$hash]);
    $yaEsta = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/* La matriz se manda ya armada para pintarla sin recalcular en el navegador. */
$filasMatriz = [];
foreach ($matriz['filas'] as $sucursal => $celdas) {
    $fila = ['sucursal' => $sucursal, 'celdas' => [], 'total' => 0];
    foreach ($matriz['tipos'] as $tipoId => $nombre) {
        $n = (int)($celdas[$tipoId] ?? 0);
        $fila['celdas'][] = ['tipo_id' => $tipoId, 'cantidad' => $n];
        $fila['total'] += $n;
    }
    $filasMatriz[] = $fila;
}
$totalesMatriz = [];
foreach ($matriz['tipos'] as $tipoId => $nombre) {
    $totalesMatriz[] = ['tipo_id' => $tipoId, 'tipo' => $nombre, 'cantidad' => (int)($matriz['totales'][$tipoId] ?? 0)];
}

responderLicMs([
    'ok' => true,
    'hash' => $hash,
    'encabezados' => $csv['encabezados'],
    'columnas' => $columnas,
    'usuarios' => count($csv['filas']),
    'lineas' => $resuelto['lineas'],
    'sin_tipo' => $resuelto['sin_tipo'],
    'sin_sucursal' => $resuelto['sin_sucursal'],
    'matriz' => ['tipos' => $totalesMatriz, 'filas' => $filasMatriz],
    'tipos' => array_values($resuelto['catalogo']['tipos']),
    'sucursales' => sucursalesConocidasLicenciasMs($pdo),
    'ya_importado' => $yaEsta,
]);
