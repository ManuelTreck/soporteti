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
if (!in_array($tipo, ['usuarios', 'productos', 'factura'], true)) $tipo = 'usuarios';
$archivo = $_FILES['archivo'] ?? null;

if (!$archivo || (int)($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$archivo['tmp_name'])) {
    responderLicMs(['ok' => false, 'error' => 'No llegó el archivo.'], 400);
}
$nombreArchivo = (string)($archivo['name'] ?? '');
$ext = strtolower(pathinfo($nombreArchivo, PATHINFO_EXTENSION));
/* Los exportes del tenant son CSV; el detalle del proveedor llega en Excel. */
$permitidas = $tipo === 'factura' ? ['csv', 'txt', 'xlsx', 'xlsm', 'pdf'] : ['csv', 'txt'];
if (!in_array($ext, $permitidas, true)) {
    responderLicMs(['ok' => false, 'error' => $tipo === 'factura' ? 'Tiene que ser un PDF, un Excel o un CSV.' : 'Tiene que ser un CSV.'], 400);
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

/* ---------- Detalle de la factura del proveedor ---------- */
if ($tipo === 'factura') {
    $proveedor = trim((string)($_POST['proveedor'] ?? ''));
    /* Si la pantalla no mandó proveedor, se usa el que reconoció el propio
       documento por el RUT o el nombre del emisor. */
    if ($proveedor === '') $proveedor = trim((string)($csv['proveedor'] ?? ''));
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
        'factura_numero' => (string)($csv['factura_numero'] ?? ''),
        'factura_fecha' => (string)($csv['factura_fecha'] ?? ''),
        'encabezados' => $csv['encabezados'],
    ]);
}

/* ---------- CSV de productos: quién vende qué ---------- */
if ($tipo === 'productos') {
    $resuelto = resolverProductosLicenciasMs($pdo, $csv['filas']);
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
