<?php
ob_start();
require 'conexion.php';
require 'auth.php';
require_once 'starlink_lib.php';       // desglose de la cuenta Starlink por antena
require_once 'licencias_ms_lib.php';   // desglose de las licencias Microsoft por sucursal
require_once 'secciones_reparto_lib.php'; // secciones que se crean desde la página
require_once 'papelera_lib.php';       // lo eliminado se puede recuperar 30 días

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

/* El valor unitario de una licencia puede no ser redondo: cuando se juntan
   las de los dos proveedores, 1.044.130 entre 30 da 34.804,33. Mostrarlo
   truncado hacía que cantidad × c/u no diera el total de la fila. */
function unitarioLicencia($valor): string {
    $v = (float)$valor;
    $decimales = (abs($v - round($v)) < 0.005) ? 0 : 2;
    return '$' . number_format($v, $decimales, ',', '.');
}

function textoCompra($valor, int $max): string {
    $valor = trim((string)($valor ?? ''));
    return function_exists('mb_substr') ? mb_substr($valor, 0, $max, 'UTF-8') : substr($valor, 0, $max);
}

/* Monto en formato chileno: acepta "1.045.891", "$1045891" o "1045891,50". */
function montoCompra($valor): ?float {
    $v = trim((string)($valor ?? ''));
    if ($v === '') return null;
    $v = str_replace(['$', ' ', '.'], '', $v);
    $v = str_replace(',', '.', $v);
    return is_numeric($v) ? (float)$v : null;
}

function moneyCompra($n): string {
    if ($n === null || $n === '' || !is_numeric($n)) return 'Sin monto';
    return '$' . number_format((float)$n, 0, ',', '.');
}

function fechaValidaCompra($fecha): bool {
    $f = trim((string)($fecha ?? ''));
    return $f !== '' && $f !== '0000-00-00' && strtoupper($f) !== 'NULL' && strtotime($f) !== false;
}

function fechaCompra($fecha, string $fallback = 'Sin fecha'): string {
    return fechaValidaCompra($fecha) ? date('d-m-Y', strtotime((string)$fecha)) : $fallback;
}

function fechaInputCompra($fecha): string {
    return fechaValidaCompra($fecha) ? date('Y-m-d', strtotime((string)$fecha)) : '';
}

/* Deja el nombre del archivo sin tildes ni caracteres raros. */
function nombreArchivoSeguroCompra($nombre): string {
    $nombre = trim((string)($nombre ?? 'documento'));
    $nombre = preg_replace('/\.[^.]+$/', '', $nombre);
    $nombre = str_replace(
        ['á','é','í','ó','ú','Á','É','Í','Ó','Ú','ñ','Ñ','ü','Ü'],
        ['a','e','i','o','u','A','E','I','O','U','n','N','u','U'],
        $nombre
    );
    $nombre = preg_replace('/[^A-Za-z0-9_\-]+/', '_', $nombre);
    $nombre = trim($nombre, '_-');
    $nombre = $nombre !== '' ? $nombre : 'documento';
    return function_exists('mb_substr') ? mb_substr($nombre, 0, 40, 'UTF-8') : substr($nombre, 0, 40);
}

/* Guarda un adjunto en uploads/compras y devuelve la ruta relativa.
   Devuelve '' si no se envió archivo. Lanza excepción si el archivo no sirve. */
function guardarArchivoCompra($archivo, int $compraId, string $tipo, string $slugBase, string $formato = 'documento'): string {
    if (!is_array($archivo)) return '';
    $error = $archivo['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE || trim((string)($archivo['name'] ?? '')) === '') return '';
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string)($archivo['tmp_name'] ?? ''))) {
        throw new RuntimeException('No se pudo recibir el archivo (revisa el tamaño y vuelve a intentar).');
    }

    /* Las cotizaciones y las OC son documentos escaneados; los exportes del
       tenant son CSV. Cada uno con su lista, para no abrir la puerta de más. */
    if ($formato === 'csv') {
        /* El CSV del tenant, o el mismo exporte en Excel. */
        $permitidas = ['csv', 'txt', 'xlsx', 'xlsm'];
        $mimesOk = ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel',
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'application/vnd.ms-excel.sheet.macroEnabled.12', 'application/zip', 'application/octet-stream'];
        $aviso = 'Solo se permiten archivos CSV o Excel.';
    } else {
        $permitidas = ['pdf', 'jpg', 'jpeg', 'png'];
        $mimesOk = ['application/pdf', 'image/jpeg', 'image/png'];
        $aviso = 'Solo se permiten archivos PDF, JPG o PNG.';
    }

    $nombreOriginal = basename((string)$archivo['name']);
    $ext = strtolower(pathinfo($nombreOriginal, PATHINFO_EXTENSION));
    if (!in_array($ext, $permitidas, true)) {
        throw new RuntimeException($aviso);
    }
    if ((int)($archivo['size'] ?? 0) > 25 * 1024 * 1024) {
        throw new RuntimeException('El archivo supera el máximo de 25 MB.');
    }

    // Valida el contenido real, no solo la extensión.
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $mime = (string)finfo_file($finfo, (string)$archivo['tmp_name']);
            finfo_close($finfo);
            if ($mime !== '' && !in_array($mime, $mimesOk, true)) {
                throw new RuntimeException('El contenido del archivo no corresponde a lo esperado.');
            }
        }
    }

    $dir = __DIR__ . '/uploads/compras';
    if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
        throw new RuntimeException('No se pudo crear la carpeta uploads/compras.');
    }

    $nuevoNombre = 'compra_' . $compraId . '_' . $tipo . '_' . date('Ymd_His') . '_' . nombreArchivoSeguroCompra($slugBase) . '.' . $ext;
    $destino = $dir . '/' . $nuevoNombre;
    if (!move_uploaded_file((string)$archivo['tmp_name'], $destino)) {
        throw new RuntimeException('No se pudo guardar el archivo en uploads/compras.');
    }
    return 'uploads/compras/' . $nuevoNombre;
}

/* Borra un adjunto solo si está dentro de uploads/compras. */
function borrarArchivoCompra($ruta): void {
    $ruta = trim((string)($ruta ?? ''));
    if ($ruta === '' || strpos($ruta, 'uploads/compras/') !== 0 || strpos($ruta, '..') !== false) return;
    $path = __DIR__ . '/' . $ruta;
    if (is_file($path)) @unlink($path);
}

// Quiénes suelen pedir compras. Si aparece alguien más, se usa "Otro" y se escribe.
$SOLICITANTES_COMPRA = ['Manuel Hidalgo', 'Benjamin Henriquez'];

$ESTADOS_COMPRA = [
    'pendiente_oc' => 'Pendiente de OC',
    'con_oc'       => 'Con OC',
    'recibida'     => 'Recibida',
    'anulada'      => 'Anulada',
];

function asegurarTablaCompras(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS compras_ti (
            id INT AUTO_INCREMENT PRIMARY KEY,
            detalle VARCHAR(255) NOT NULL,
            proveedor VARCHAR(180) DEFAULT NULL,
            monto DECIMAL(14,2) DEFAULT NULL,
            sucursal VARCHAR(120) DEFAULT NULL,
            area VARCHAR(120) DEFAULT NULL,
            solicitante VARCHAR(180) DEFAULT NULL,
            fecha_cotizacion DATE DEFAULT NULL,
            numero_oc VARCHAR(60) DEFAULT NULL,
            fecha_oc DATE DEFAULT NULL,
            estado VARCHAR(30) NOT NULL DEFAULT 'pendiente_oc',
            archivo_cotizacion VARCHAR(255) DEFAULT NULL,
            archivo_oc VARCHAR(255) DEFAULT NULL,
            observaciones TEXT DEFAULT NULL,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            actualizado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_estado (estado),
            KEY idx_numero_oc (numero_oc),
            KEY idx_proveedor (proveedor),
            KEY idx_sucursal (sucursal)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // El detalle pasó a ser un listado de productos (una línea por producto).
    try { $pdo->exec("ALTER TABLE compras_ti MODIFY detalle TEXT NOT NULL"); } catch (Throwable $e) {}

    /* Cada artículo de la compra, con su precio y a quién va dirigido.
       Es lo que alimenta el Excel mensual (una fila por artículo). */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS compras_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            compra_id INT NOT NULL,
            orden INT NOT NULL DEFAULT 0,
            cantidad INT NOT NULL DEFAULT 1,
            descripcion VARCHAR(255) NOT NULL,
            precio DECIMAL(14,2) DEFAULT NULL,
            area VARCHAR(120) DEFAULT NULL,
            sucursal VARCHAR(120) DEFAULT NULL,
            motivo VARCHAR(120) DEFAULT NULL,
            usuario_final VARCHAR(180) DEFAULT NULL,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_compra (compra_id),
            KEY idx_area (area),
            KEY idx_sucursal_item (sucursal)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/* Motivos típicos de compra (los de la planilla que se informa cada mes). */
function motivosCompra(): array {
    return [
        'Requerimiento', 'Renovacion', 'Nuevo Trabajador', 'Reposicion equipo',
        'Mejora Rendimiento', 'Cambio equipo usado', 'Puesto trabajo nuevo',
        'Equipo robado', 'Stock', 'Otro',
    ];
}

/* Lee los artículos que vienen del formulario. */
function itemsDesdePost(array $post): array {
    $desc = (array)($post['item_descripcion'] ?? []);
    $items = [];
    foreach ($desc as $k => $d) {
        $descripcion = textoCompra($d, 255);
        if ($descripcion === '') continue;
        $items[] = [
            'cantidad'      => max(1, (int)(($post['item_cantidad'][$k] ?? 1))),
            'descripcion'   => $descripcion,
            'precio'        => montoCompra($post['item_precio'][$k] ?? ''),
            'sucursal'      => textoCompra($post['item_sucursal'][$k] ?? '', 120),
            'motivo'        => textoCompra($post['item_motivo'][$k] ?? '', 120),
            'usuario_final' => textoCompra($post['item_usuario'][$k] ?? '', 180),
        ];
    }
    return $items;
}

/* Reemplaza los artículos de una compra. */
function guardarItemsCompra(PDO $pdo, int $compraId, array $items): void {
    $pdo->prepare("DELETE FROM compras_items WHERE compra_id = ?")->execute([$compraId]);
    if (!$items) return;
    $ins = $pdo->prepare("
        INSERT INTO compras_items (compra_id, orden, cantidad, descripcion, precio, sucursal, motivo, usuario_final)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");
    foreach ($items as $orden => $it) {
        $ins->execute([
            $compraId, $orden, $it['cantidad'], $it['descripcion'], $it['precio'],
            $it['sucursal'], $it['motivo'], $it['usuario_final'],
        ]);
    }
}

try {
    asegurarTablaCompras($pdo);
} catch (Throwable $e) {
    die('Error preparando modulo de compras: ' . h($e->getMessage()));
}

/* ==========================================================
   ACCIONES (POST) - patrón PRG para que F5 no duplique
   ========================================================== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bloquearSiNoAdmin();
    $accion = $_POST['accion'] ?? '';
    $redir = 'compras.php';
    $flag = '';

    if ($accion === 'guardar') {
        $id          = (int)($_POST['id'] ?? 0);
        $proveedor   = textoCompra($_POST['proveedor'] ?? '', 180);

        // El detalle, el monto y la sucursal salen de los artículos cargados.
        $itemsCompra = itemsDesdePost($_POST);
        $lineasDetalle = [];
        $monto = null;
        $sucursalesItems = [];
        foreach ($itemsCompra as $it) {
            $lineasDetalle[] = ((int)$it['cantidad'] > 1 ? $it['cantidad'] . ' x ' : '') . $it['descripcion'];
            if ($it['precio'] !== null) $monto = (float)$monto + (float)$it['precio'];
            if ($it['sucursal'] !== '') $sucursalesItems[$it['sucursal']] = true;
        }
        $detalle = implode("\n", $lineasDetalle);
        // La compra queda con la sucursal de sus artículos; si van a varias, se marca así.
        $sucursal = count($sucursalesItems) === 1 ? (string)array_key_first($sucursalesItems)
                  : (count($sucursalesItems) > 1 ? 'Varias' : '');
        // El solicitante sale de la lista, salvo que se elija "Otro" y se escriba.
        $solicitanteOpcion = textoCompra($_POST['solicitante_opcion'] ?? '', 180);
        $solicitanteOtro   = textoCompra($_POST['solicitante_otro'] ?? '', 180);
        $solicitante = ($solicitanteOpcion === 'Otro') ? $solicitanteOtro : $solicitanteOpcion;
        $fechaCot    = fechaInputCompra($_POST['fecha_cotizacion'] ?? '');
        $observ      = textoCompra($_POST['observaciones'] ?? '', 2000);

        if (!$itemsCompra) {
            $flag = 'error&m=' . rawurlencode('Debes cargar al menos un artículo.');
        } else {
            try {
                if ($id > 0) {
                    $pdo->prepare("
                        UPDATE compras_ti
                        SET detalle = ?, proveedor = ?, monto = ?, sucursal = ?,
                            solicitante = ?, fecha_cotizacion = ?, observaciones = ?
                        WHERE id = ?
                    ")->execute([$detalle, $proveedor, $monto, $sucursal, $solicitante, ($fechaCot !== '' ? $fechaCot : null), $observ, $id]);
                    $flag = 'actualizada';
                } else {
                    $pdo->prepare("
                        INSERT INTO compras_ti (detalle, proveedor, monto, sucursal, solicitante, fecha_cotizacion, observaciones, estado)
                        VALUES (?, ?, ?, ?, ?, ?, ?, 'pendiente_oc')
                    ")->execute([$detalle, $proveedor, $monto, $sucursal, $solicitante, ($fechaCot !== '' ? $fechaCot : null), $observ]);
                    $id = (int)$pdo->lastInsertId();
                    $flag = 'creada';
                }

                guardarItemsCompra($pdo, $id, $itemsCompra);

                // El adjunto se guarda después de tener el id, para nombrarlo con él.
                $rutaCot = guardarArchivoCompra($_FILES['archivo_cotizacion'] ?? null, $id, 'cotizacion', $proveedor !== '' ? $proveedor : $detalle);
                if ($rutaCot !== '') {
                    $anterior = (string)$pdo->query("SELECT archivo_cotizacion FROM compras_ti WHERE id = " . (int)$id)->fetchColumn();
                    $pdo->prepare("UPDATE compras_ti SET archivo_cotizacion = ? WHERE id = ?")->execute([$rutaCot, $id]);
                    if ($anterior !== '' && $anterior !== $rutaCot) borrarArchivoCompra($anterior);
                }
            } catch (Throwable $e) {
                $flag = 'error&m=' . rawurlencode($e->getMessage());
            }
        }
    }

    if ($accion === 'asignar_oc') {
        $id       = (int)($_POST['id'] ?? 0);
        $numeroOc = textoCompra($_POST['numero_oc'] ?? '', 60);
        $fechaOc  = fechaInputCompra($_POST['fecha_oc'] ?? '');

        if ($id <= 0 || $numeroOc === '') {
            $flag = 'error&m=' . rawurlencode('Debes indicar el número de la orden de compra.');
        } else {
            try {
                $actual = $pdo->prepare("SELECT estado, archivo_oc FROM compras_ti WHERE id = ?");
                $actual->execute([$id]);
                $fila = $actual->fetch(PDO::FETCH_ASSOC) ?: [];
                $estadoActual = (string)($fila['estado'] ?? 'pendiente_oc');
                // Al asignar la OC, una compra pendiente pasa sola a "Con OC".
                $estadoNuevo = ($estadoActual === 'pendiente_oc' || $estadoActual === '') ? 'con_oc' : $estadoActual;

                $pdo->prepare("UPDATE compras_ti SET numero_oc = ?, fecha_oc = ?, estado = ? WHERE id = ?")
                    ->execute([$numeroOc, ($fechaOc !== '' ? $fechaOc : null), $estadoNuevo, $id]);

                $rutaOc = guardarArchivoCompra($_FILES['archivo_oc'] ?? null, $id, 'oc', 'OC_' . $numeroOc);
                if ($rutaOc !== '') {
                    $anterior = (string)($fila['archivo_oc'] ?? '');
                    $pdo->prepare("UPDATE compras_ti SET archivo_oc = ? WHERE id = ?")->execute([$rutaOc, $id]);
                    if ($anterior !== '' && $anterior !== $rutaOc) borrarArchivoCompra($anterior);
                }
                $flag = 'oc';
            } catch (Throwable $e) {
                $flag = 'error&m=' . rawurlencode($e->getMessage());
            }
        }
    }

    if ($accion === 'cambiar_estado') {
        $id     = (int)($_POST['id'] ?? 0);
        $estado = trim((string)($_POST['estado'] ?? ''));
        if ($id > 0 && isset($ESTADOS_COMPRA[$estado])) {
            try {
                $pdo->prepare("UPDATE compras_ti SET estado = ? WHERE id = ?")->execute([$estado, $id]);
                $flag = 'estado';
            } catch (Throwable $e) {
                $flag = 'error&m=' . rawurlencode($e->getMessage());
            }
        } else {
            $flag = 'error&m=' . rawurlencode('Estado no válido.');
        }
    }

    if ($accion === 'eliminar') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            $sel = $pdo->prepare("SELECT archivo_cotizacion, archivo_oc FROM compras_ti WHERE id = ?");
            $sel->execute([$id]);
            $fila = $sel->fetch(PDO::FETCH_ASSOC) ?: [];
            $pdo->prepare("DELETE FROM compras_items WHERE compra_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM compras_ti WHERE id = ?")->execute([$id]);
            borrarArchivoCompra($fila['archivo_cotizacion'] ?? '');
            borrarArchivoCompra($fila['archivo_oc'] ?? '');
            $flag = 'eliminada';
        } catch (Throwable $e) {
            $flag = 'error&m=' . rawurlencode($e->getMessage());
        }
    }

    /* ---------- Starlink: guardar el desglose de un mes ----------
       El detalle viene del PDF ya analizado, con la sucursal de cada línea
       resuelta en pantalla. Acá solo se guarda. */
    if ($accion === 'starlink_guardar') {
        try {
            asegurarTablasStarlink($pdo);
            $lineasPost = json_decode((string)($_POST['stl_lineas'] ?? '[]'), true);
            if (!is_array($lineasPost) || !$lineasPost) throw new RuntimeException('No llegó el detalle del desglose.');

            $hash = trim((string)($_POST['stl_hash'] ?? ''));
            if ($hash !== '') {
                $yaSt = $pdo->prepare("SELECT periodo FROM starlink_cuentas WHERE hash_desglose = ? LIMIT 1");
                $yaSt->execute([$hash]);
                $yaPeriodo = $yaSt->fetchColumn();
                if ($yaPeriodo !== false) {
                    throw new RuntimeException('Ese mismo desglose ya está importado (período ' . $yaPeriodo . ').');
                }
            }

            /* El desglose es el objetivo: una linea sin nombre no sirve. */
            $sinSucursal = 0;
            foreach ($lineasPost as $l) {
                if (trim((string)($l['sucursal'] ?? '')) === '') $sinSucursal++;
            }
            if ($sinSucursal > 0) {
                throw new RuntimeException('Quedan ' . $sinSucursal . ' línea(s) sin nombre.');
            }

            $totalLineas = 0.0;
            foreach ($lineasPost as $l) $totalLineas += montoStarlink($l['importe'] ?? 0);
            $facturaMonto = montoCompra($_POST['stl_factura_monto'] ?? '');
            $totalPdf = montoStarlink($_POST['stl_total_pdf'] ?? 0);
            /* Cuadra si el desglose coincide con lo facturado, con la tolerancia
               de los redondeos de $1 por línea. */
            $cuadra = ($facturaMonto !== null && abs($totalLineas - $facturaMonto) <= STARLINK_TOLERANCIA) ? 1 : 0;

            $fechaRecibo = fechaValidaCompra($_POST['stl_fecha_recibo'] ?? '') ? trim((string)$_POST['stl_fecha_recibo']) : null;
            $pdo->prepare("
                INSERT INTO starlink_cuentas
                    (recibo_numero, cuenta, fecha_recibo, periodo, total_lineas, total_pdf,
                     factura_numero, factura_fecha, factura_monto, cuadra, hash_desglose, creado_por)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                textoCompra($_POST['stl_recibo'] ?? '', 60),
                textoCompra($_POST['stl_cuenta'] ?? '', 60),
                $fechaRecibo,
                $fechaRecibo ? substr($fechaRecibo, 0, 7) : null,
                $totalLineas,
                $totalPdf,
                textoCompra($_POST['stl_factura_numero'] ?? '', 60),
                fechaValidaCompra($_POST['stl_factura_fecha'] ?? '') ? trim((string)$_POST['stl_factura_fecha']) : null,
                $facturaMonto,
                $cuadra,
                $hash !== '' ? $hash : null,
                quienBorraPapelera(),
            ]);
            $cuentaId = (int)$pdo->lastInsertId();

            $insLinea = $pdo->prepare("
                INSERT INTO starlink_lineas
                    (cuenta_id, tabla, linea_num, descripcion, kit, sucursal_pdf, sucursal,
                     cantidad, precio_unitario, impuesto, importe)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $recordarKit = $pdo->prepare("
                INSERT INTO starlink_antenas (kit, sucursal, nombre_pdf) VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE sucursal = VALUES(sucursal), nombre_pdf = VALUES(nombre_pdf)
            ");
            foreach ($lineasPost as $l) {
                $kit = textoCompra($l['kit'] ?? '', 60);
                $sucursal = textoCompra($l['sucursal'] ?? '', 120);
                $insLinea->execute([
                    $cuentaId,
                    ($l['tabla'] ?? 'servicio') === 'adicional' ? 'adicional' : 'servicio',
                    (int)($l['linea_num'] ?? 0),
                    textoCompra($l['descripcion'] ?? '', 255),
                    $kit,
                    textoCompra($l['sucursal_pdf'] ?? '', 120),
                    $sucursal,
                    (int)($l['cantidad'] ?? 1),
                    montoStarlink($l['precio_unitario'] ?? 0),
                    montoStarlink($l['impuesto'] ?? 0),
                    montoStarlink($l['importe'] ?? 0),
                ]);
                /* Se aprende a qué sucursal pertenece cada antena. */
                if ($kit !== '' && $sucursal !== '') {
                    $recordarKit->execute([$kit, $sucursal, textoCompra($l['sucursal_pdf'] ?? '', 120)]);
                }
            }

            /* Los dos PDFs quedan guardados junto a los de compras. */
            $slugStl = 'starlink_' . ($fechaRecibo ? substr($fechaRecibo, 0, 7) : date('Y-m'));
            $rutaDes = guardarArchivoCompra($_FILES['stl_archivo_desglose'] ?? null, $cuentaId, 'starlink_desglose', $slugStl);
            $rutaFac = guardarArchivoCompra($_FILES['stl_archivo_factura'] ?? null, $cuentaId, 'starlink_factura', $slugStl);
            if ($rutaDes !== '' || $rutaFac !== '') {
                $pdo->prepare("UPDATE starlink_cuentas SET archivo_desglose = COALESCE(NULLIF(?, ''), archivo_desglose), archivo_factura = COALESCE(NULLIF(?, ''), archivo_factura) WHERE id = ?")
                    ->execute([$rutaDes, $rutaFac, $cuentaId]);
            }

            $flag = $cuadra ? 'stl_ok' : 'stl_descuadre';
            $redir = 'compras.php';
        } catch (Throwable $e) {
            $flag = 'error&m=' . rawurlencode($e->getMessage());
            $redir = 'compras.php';
        }
    }

    if ($accion === 'starlink_eliminar') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            asegurarTablasStarlink($pdo);
            $selStl = $pdo->prepare("SELECT periodo, recibo_numero FROM starlink_cuentas WHERE id = ?");
            $selStl->execute([$id]);
            $filaStl = $selStl->fetch(PDO::FETCH_ASSOC) ?: [];
            /* Pasa a la papelera con su detalle: recuperable 30 días. */
            $seGuardo = enviarAPapelera(
                $pdo, 'starlink', 'starlink_cuentas', $id,
                'Starlink ' . trim((string)($filaStl['periodo'] ?? '')) . ' · ' . trim((string)($filaStl['recibo_numero'] ?? '')),
                '',
                [['tabla' => 'starlink_lineas', 'columna' => 'cuenta_id']]
            );
            if (!$seGuardo) throw new RuntimeException('No se pudo enviar el desglose a la papelera.');
            /* Los PDFs se dejan en disco: si se recupera, siguen ahí. */
            $flag = 'stl_eliminada';
            $redir = 'compras.php';
        } catch (Throwable $e) {
            $flag = 'error&m=' . rawurlencode($e->getMessage());
            $redir = 'compras.php';
        }
    }

    /* ---------- Licencias Microsoft: guardar el desglose de un mes ----------
       Del CSV de usuarios sale quién tiene qué; del de productos, quién se lo
       vende; y los montos se escriben a mano desde la factura. */
    if ($accion === 'licms_guardar') {
        $enTransaccionLic = false;
        try {
            asegurarTablasLicenciasMs($pdo);

            $lineasPost = json_decode((string)($_POST['licms_lineas'] ?? '[]'), true);
            if (!is_array($lineasPost) || !$lineasPost) throw new RuntimeException('No llegó el detalle de las licencias.');
            $suscPost = json_decode((string)($_POST['licms_suscripciones'] ?? '[]'), true);
            if (!is_array($suscPost)) $suscPost = [];
            $factPost = json_decode((string)($_POST['licms_facturas'] ?? '[]'), true);
            if (!is_array($factPost)) $factPost = [];

            $hash = trim((string)($_POST['licms_hash'] ?? ''));
            if ($hash !== '') {
                $yaSt = $pdo->prepare("SELECT periodo FROM licencias_ms_periodos WHERE hash_csv = ? LIMIT 1");
                $yaSt->execute([$hash]);
                $yaPeriodo = $yaSt->fetchColumn();
                if ($yaPeriodo !== false) {
                    throw new RuntimeException('Ese mismo CSV ya está importado (período ' . $yaPeriodo . ').');
                }
            }

            /* Sin sucursal no hay desglose, que es justamente lo que se busca. */
            $sinSucursal = 0;
            foreach ($lineasPost as $l) {
                if (trim((string)($l['sucursal'] ?? '')) === '') $sinSucursal++;
            }
            if ($sinSucursal > 0) {
                throw new RuntimeException('Quedan ' . $sinSucursal . ' licencia(s) sin sucursal asignada.');
            }

            $periodo = trim((string)($_POST['licms_periodo'] ?? ''));
            /* Sin mes: el anterior, que es el que se paga (la factura viene con un mes de desfase). */
            if (!preg_match('/^\d{4}-\d{2}$/', $periodo)) $periodo = date('Y-m', strtotime('first day of last month'));

            $catalogoLic = catalogoLicenciasMs($pdo);
            $repartoPrevio = repartirLicenciasMs($lineasPost, $factPost, $suscPost, $catalogoLic);

            $pdo->beginTransaction();
            $enTransaccionLic = true;

            $pdo->prepare("
                INSERT INTO licencias_ms_periodos
                    (periodo, hash_csv, total_asignado, total_facturado, cuadra, creado_por)
                VALUES (?, ?, ?, ?, ?, ?)
            ")->execute([
                $periodo,
                $hash !== '' ? $hash : null,
                $repartoPrevio['total_asignado'],
                $repartoPrevio['total_facturado'],
                $repartoPrevio['cuadra'] ? 1 : 0,
                quienBorraPapelera(),
            ]);
            $periodoId = (int)$pdo->lastInsertId();

            $insU = $pdo->prepare("
                INSERT INTO licencias_ms_usuarios
                    (periodo_id, upn, display_name, office_csv, licencia_cruda, tipo_id, sucursal, area, area_csv, area_maestro)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            foreach ($lineasPost as $l) {
                $tipoId = (isset($l['tipo_id']) && $l['tipo_id'] !== null && $l['tipo_id'] !== '') ? (int)$l['tipo_id'] : null;
                $insU->execute([
                    $periodoId,
                    textoCompra($l['upn'] ?? '', 220),
                    textoCompra($l['display_name'] ?? '', 220),
                    textoCompra($l['office_csv'] ?? '', 120),
                    textoCompra($l['licencia_cruda'] ?? '', 200),
                    $tipoId,
                    textoCompra($l['sucursal'] ?? '', 120),
                    textoCompra($l['area'] ?? '', 120),
                    textoCompra($l['area_csv'] ?? '', 120),
                    textoCompra($l['area_maestro'] ?? '', 120),
                ]);
            }

            /* Los correos que no están en el maestro quedan anotados para
               que el mes siguiente salgan resueltos solos. */
            recordarCorreosLicenciasMs($pdo, $lineasPost);

            $insS = $pdo->prepare("
                INSERT INTO licencias_ms_suscripciones
                    (periodo_id, tipo_id, producto_crudo, proveedor, perfil, compradas, asignadas)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            foreach ($suscPost as $s) {
                $tipoId = (isset($s['tipo_id']) && $s['tipo_id'] !== null && $s['tipo_id'] !== '') ? (int)$s['tipo_id'] : null;
                $insS->execute([
                    $periodoId,
                    $tipoId,
                    textoCompra($s['producto_crudo'] ?? '', 200),
                    textoCompra($s['proveedor'] ?? '', 120),
                    textoCompra($s['perfil'] ?? '', 190),
                    (int)($s['compradas'] ?? 0),
                    (int)($s['asignadas'] ?? 0),
                ]);
            }

            $insF = $pdo->prepare("
                INSERT INTO licencias_ms_facturas
                    (periodo_id, proveedor, factura_numero, factura_fecha, tipo_id, concepto,
                     cantidad, valor_total, reparto, sucursal_fija, reparto_tipo_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            foreach ($factPost as $f) {
                $valor = montoLicenciasMs($f['valor_total'] ?? 0);
                if ($valor <= 0) continue;
                $tipoId = (isset($f['tipo_id']) && $f['tipo_id'] !== null && $f['tipo_id'] !== '') ? (int)$f['tipo_id'] : null;
                $repartoF = (string)($f['reparto'] ?? 'prorrata');
                if (!in_array($repartoF, ['prorrata', 'sucursal', 'aparte', 'tipo'], true)) $repartoF = 'prorrata';
                $insF->execute([
                    $periodoId,
                    textoCompra($f['proveedor'] ?? '', 120),
                    textoCompra($f['factura_numero'] ?? '', 60),
                    fechaValidaCompra($f['factura_fecha'] ?? '') ? trim((string)$f['factura_fecha']) : null,
                    $tipoId,
                    textoCompra($f['concepto'] ?? '', 120),
                    (int)($f['cantidad'] ?? 0),
                    $valor,
                    $repartoF,
                    textoCompra($f['sucursal_fija'] ?? '', 120),
                    (isset($f['reparto_tipo_id']) && $f['reparto_tipo_id'] !== '' && $f['reparto_tipo_id'] !== null) ? (int)$f['reparto_tipo_id'] : null,
                ]);
            }

            /* Los centros de costo de recursos humanos, si vinieron en el mismo
               viaje. No son del mes: es una tabla por persona que se actualiza,
               asi que se guardan igual aunque el mes ya exista. */
            $centrosPost = json_decode((string)($_POST['licms_centros'] ?? '[]'), true);
            $resumenCentros = null;
            if (is_array($centrosPost) && $centrosPost) {
                $resumenCentros = guardarCentrosLicenciasMs($pdo, $centrosPost);
            }

            /* El CSV de usuarios queda guardado por si hay que revisar. */
            $slugLic = 'licencias_ms_' . $periodo;
            $rutaCsv = guardarArchivoCompra($_FILES['licms_archivo_usuarios'] ?? null, $periodoId, 'licencias_usuarios', $slugLic, 'csv');
            $rutaProd = guardarArchivoCompra($_FILES['licms_archivo_productos'] ?? null, $periodoId, 'licencias_productos', $slugLic, 'csv');
            if ($rutaCsv !== '' || $rutaProd !== '') {
                $pdo->prepare("UPDATE licencias_ms_periodos SET archivo_csv = COALESCE(NULLIF(?, ''), archivo_csv), archivo_productos = COALESCE(NULLIF(?, ''), archivo_productos) WHERE id = ?")
                    ->execute([$rutaCsv, $rutaProd, $periodoId]);
            }

            $pdo->commit();
            $enTransaccionLic = false;

            $flag = $repartoPrevio['cuadra'] ? 'licms_ok' : 'licms_descuadre';
            $redir = 'compras.php';
        } catch (Throwable $e) {
            if ($enTransaccionLic) $pdo->rollBack();
            $flag = 'error&m=' . rawurlencode($e->getMessage());
            $redir = 'compras.php';
        }
    }

    /*
       AGREGAR UNA FACTURA A UN MES YA GUARDADO
       Para cuando la factura del segundo proveedor llega dias despues. Se le
       suman las lineas al mes que ya existe y se recalculan sus totales; el
       desglose no se guarda, se recalcula al pedirlo, asi que queda al dia solo.
    */
    if ($accion === 'licms_agregar_factura') {
        $idLicFc = (int)($_POST['id'] ?? 0);
        try {
            asegurarTablasLicenciasMs($pdo);

            $stPer = $pdo->prepare("SELECT id, periodo FROM licencias_ms_periodos WHERE id = ? LIMIT 1");
            $stPer->execute([$idLicFc]);
            $perFc = $stPer->fetch(PDO::FETCH_ASSOC);
            if (!$perFc) throw new RuntimeException('No existe ese mes.');

            $lineasFc = json_decode((string)($_POST['licms_fc_lineas'] ?? '[]'), true);
            if (!is_array($lineasFc) || !$lineasFc) throw new RuntimeException('No llegó el detalle de la factura.');

            $provFc = trim((string)($_POST['licms_fc_proveedor'] ?? ''));
            $numFc  = trim((string)($_POST['licms_fc_numero'] ?? ''));
            if ($provFc === '') throw new RuntimeException('Falta de qué proveedor es la factura.');

            /* Que no se cargue dos veces la misma factura. */
            if ($numFc !== '') {
                $stYa = $pdo->prepare("
                    SELECT COUNT(*) FROM licencias_ms_facturas
                    WHERE periodo_id = ? AND TRIM(COALESCE(factura_numero,'')) = ? AND TRIM(proveedor) = ?
                ");
                $stYa->execute([$idLicFc, $numFc, $provFc]);
                if ((int)$stYa->fetchColumn() > 0) {
                    throw new RuntimeException('La factura ' . $numFc . ' de ' . $provFc . ' ya está cargada en este mes.');
                }
            }

            $pdo->beginTransaction();

            $stIns = $pdo->prepare("
                INSERT INTO licencias_ms_facturas
                    (periodo_id, proveedor, factura_numero, factura_fecha, tipo_id, concepto, cantidad, valor_total, reparto, sucursal_fija, reparto_tipo_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $puestas = 0;
            foreach ($lineasFc as $lf) {
                $tipoFc = (isset($lf['tipo_id']) && $lf['tipo_id'] !== null && $lf['tipo_id'] !== '') ? (int)$lf['tipo_id'] : null;
                $valFc = valorFacturaLicenciasMs($lf['valor_total'] ?? 0);
                if ($tipoFc === null && $valFc <= 0) continue;
                $fechaFc = trim((string)($_POST['licms_fc_fecha'] ?? ''));
                $stIns->execute([
                    $idLicFc,
                    $provFc,
                    $numFc !== '' ? $numFc : null,
                    preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaFc) ? $fechaFc : null,
                    $tipoFc,
                    $tipoFc === null ? trim((string)($lf['concepto'] ?? $lf['producto'] ?? 'Cargo suelto')) : null,
                    (int)($lf['cantidad'] ?? 0),
                    $valFc,
                    'prorrata',
                    null,
                    null,
                ]);
                $puestas++;
            }
            if ($puestas === 0) throw new RuntimeException('Ninguna línea de la factura se pudo reconocer.');

            /* Se cierra la transacción ANTES de recalcular: el recálculo pasa por
               asegurarTablasLicenciasMs(), que corre CREATE TABLE IF NOT EXISTS, y
               MySQL cierra la transacción sola con cualquier DDL. Si se dejaba para
               después, el commit reventaba con "no active transaction" aunque los
               datos sí quedaran guardados. */
            $pdo->commit();

            /* Los totales del mes se recalculan con la factura nueva adentro. */
            $repFc = desgloseGuardadoLicenciasMs($pdo, $idLicFc);
            $pdo->prepare("
                UPDATE licencias_ms_periodos
                SET total_asignado = ?, total_facturado = ?, cuadra = ?
                WHERE id = ?
            ")->execute([
                $repFc['total_asignado'],
                $repFc['total_facturado'],
                abs((float)$repFc['total_asignado'] - (float)$repFc['total_facturado']) <= 2 ? 1 : 0,
                $idLicFc,
            ]);

            $flag = 'aviso&m=' . rawurlencode('Se agregó la factura ' . ($numFc !== '' ? $numFc . ' ' : '') . 'de ' . $provFc
                  . ': ' . $puestas . ' línea(s). El mes quedó en ' . moneyCompra($repFc['total_facturado']) . ' facturado.');
            $redir = 'compras.php';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $flag = 'error&m=' . rawurlencode($e->getMessage());
            $redir = 'compras.php';
        }
    }

    if ($accion === 'licms_agregar_productos') {
        $idLicPr = (int)($_POST['id'] ?? 0);
        try {
            asegurarTablasLicenciasMs($pdo);

            $stPer = $pdo->prepare("SELECT id, periodo FROM licencias_ms_periodos WHERE id = ? LIMIT 1");
            $stPer->execute([$idLicPr]);
            $perPr = $stPer->fetch(PDO::FETCH_ASSOC);
            if (!$perPr) throw new RuntimeException('No existe ese mes.');

            $suscPr = json_decode((string)($_POST['licms_pr_suscripciones'] ?? '[]'), true);
            if (!is_array($suscPr) || !$suscPr) throw new RuntimeException('No llegó el detalle de los productos.');

            $pdo->beginTransaction();

            /* El CSV de productos es la foto completa del tenant: se reemplaza,
               no se suma. Si no, el mismo archivo cargado dos veces duplicaría
               las licencias compradas y el reparto saldría a la mitad. */
            $pdo->prepare("DELETE FROM licencias_ms_suscripciones WHERE periodo_id = ?")->execute([$idLicPr]);

            $insPr = $pdo->prepare("
                INSERT INTO licencias_ms_suscripciones
                    (periodo_id, tipo_id, producto_crudo, proveedor, perfil, compradas, asignadas)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $puestasPr = 0;
            foreach ($suscPr as $s) {
                $tipoPr = (isset($s['tipo_id']) && $s['tipo_id'] !== null && $s['tipo_id'] !== '') ? (int)$s['tipo_id'] : null;
                $insPr->execute([
                    $idLicPr,
                    $tipoPr,
                    textoCompra($s['producto_crudo'] ?? '', 200),
                    textoCompra($s['proveedor'] ?? '', 120),
                    textoCompra($s['perfil'] ?? '', 190),
                    (int)($s['compradas'] ?? 0),
                    (int)($s['asignadas'] ?? 0),
                ]);
                $puestasPr++;
            }
            if ($puestasPr === 0) throw new RuntimeException('Ninguna suscripción se pudo reconocer.');

            /* El archivo queda guardado para poder volver a mirarlo, igual que
               cuando se carga el mes completo. */
            $rutaPr = guardarArchivoCompra($_FILES['licms_pr_archivo'] ?? null, $idLicPr,
                                           'licencias_productos', 'licencias_ms_' . $perPr['periodo'], 'csv');
            if ($rutaPr !== '') {
                $pdo->prepare("UPDATE licencias_ms_periodos SET archivo_productos = ? WHERE id = ?")
                    ->execute([$rutaPr, $idLicPr]);
            }

            /* Igual que al agregar una factura: se cierra ANTES de recalcular,
               porque el recálculo pasa por asegurarTablasLicenciasMs() y MySQL
               cierra la transacción sola con cualquier DDL. */
            $pdo->commit();

            $repPr = desgloseGuardadoLicenciasMs($pdo, $idLicPr);
            $pdo->prepare("
                UPDATE licencias_ms_periodos
                SET total_asignado = ?, total_facturado = ?, cuadra = ?
                WHERE id = ?
            ")->execute([
                $repPr['total_asignado'],
                $repPr['total_facturado'],
                abs((float)$repPr['total_asignado'] - (float)$repPr['total_facturado']) <= 2 ? 1 : 0,
                $idLicPr,
            ]);

            $flag = 'aviso&m=' . rawurlencode('Se cargaron ' . $puestasPr . ' suscripción(es) al mes ' . $perPr['periodo']
                  . '. Ahora se sabe cuántas licencias compró cada proveedor.');
            $redir = 'compras.php';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $flag = 'error&m=' . rawurlencode($e->getMessage());
            $redir = 'compras.php';
        }
    }

    if ($accion === 'licms_eliminar') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            asegurarTablasLicenciasMs($pdo);
            $selLic = $pdo->prepare("SELECT periodo FROM licencias_ms_periodos WHERE id = ?");
            $selLic->execute([$id]);
            $filaLic = $selLic->fetch(PDO::FETCH_ASSOC) ?: [];
            $seGuardo = enviarAPapelera(
                $pdo, 'licencias_ms', 'licencias_ms_periodos', $id,
                'Licencias Microsoft ' . trim((string)($filaLic['periodo'] ?? '')),
                '',
                [
                    ['tabla' => 'licencias_ms_usuarios', 'columna' => 'periodo_id'],
                    ['tabla' => 'licencias_ms_suscripciones', 'columna' => 'periodo_id'],
                    ['tabla' => 'licencias_ms_facturas', 'columna' => 'periodo_id'],
                ]
            );
            if (!$seGuardo) throw new RuntimeException('No se pudo enviar el desglose a la papelera.');
            $flag = 'licms_eliminada';
            $redir = 'compras.php';
        } catch (Throwable $e) {
            $flag = 'error&m=' . rawurlencode($e->getMessage());
            $redir = 'compras.php';
        }
    }

    /* ---------- Secciones creadas desde la página ---------- */
    if ($accion === 'seccion_crear') {
        try {
            $nuevaId = crearSeccionReparto(
                $pdo,
                (string)($_POST['sec_titulo'] ?? ''),
                (string)($_POST['sec_icono'] ?? 'fa-folder'),
                (string)($_POST['sec_ayuda'] ?? '')
            );
            $seccionNueva = seccionRepartoPorId($pdo, $nuevaId);
            $flag = 'sec_creada';
            $redir = 'compras.php?panel=sec_' . rawurlencode((string)($seccionNueva['clave'] ?? ''));
        } catch (Throwable $e) {
            $flag = 'error&m=' . rawurlencode($e->getMessage());
            $redir = 'compras.php';
        }
    }

    if ($accion === 'seccion_eliminar') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            asegurarTablasSecciones($pdo);
            $sec = seccionRepartoPorId($pdo, $id);
            if (!$sec) throw new RuntimeException('Esa sección ya no existe.');
            /* Las facturas de la sección se van con ella a la papelera. */
            foreach (facturasSeccion($pdo, $id) as $fac) {
                enviarAPapelera(
                    $pdo, 'reparto', 'secciones_reparto_facturas', (int)$fac['id'],
                    trim((string)$sec['titulo']) . ' ' . trim((string)$fac['periodo']),
                    '',
                    [['tabla' => 'secciones_reparto_detalle', 'columna' => 'factura_id']]
                );
            }
            enviarAPapelera($pdo, 'reparto', 'secciones_reparto', $id, 'Sección ' . trim((string)$sec['titulo']), '');
            $flag = 'sec_eliminada';
            $redir = 'compras.php';
        } catch (Throwable $e) {
            $flag = 'error&m=' . rawurlencode($e->getMessage());
            $redir = 'compras.php';
        }
    }

    /* Guardar la factura del mes y su reparto. Los montos se escriben: acá
       solo se comprueba que sumen el total del documento. */
    if ($accion === 'seccion_factura_guardar') {
        $seccionId = (int)($_POST['sec_id'] ?? 0);
        try {
            asegurarTablasSecciones($pdo);
            $sec = seccionRepartoPorId($pdo, $seccionId);
            if (!$sec) throw new RuntimeException('No se encontró la sección.');

            $montoTotal = montoSeccion($_POST['sec_monto'] ?? 0);
            if ($montoTotal <= 0) throw new RuntimeException('Escribe el monto total de la factura.');

            /* El reparto llega como sucursal => monto. */
            $repartoPost = $_POST['sec_reparto'] ?? [];
            if (!is_array($repartoPost)) $repartoPost = [];
            $detalle = [];
            $repartido = 0.0;
            foreach ($repartoPost as $sucursal => $valor) {
                $monto = montoSeccion($valor);
                if ($monto <= 0) continue;
                $detalle[] = ['sucursal' => textoCompra($sucursal, 120), 'monto' => $monto];
                $repartido += $monto;
            }
            if (!$detalle) throw new RuntimeException('Reparte el monto entre al menos una sucursal.');

            $periodo = trim((string)($_POST['sec_periodo'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}$/', $periodo)) $periodo = date('Y-m');
            $cuadra = abs($repartido - $montoTotal) <= SECREP_TOLERANCIA ? 1 : 0;

            $pdo->beginTransaction();
            $pdo->prepare("
                INSERT INTO secciones_reparto_facturas
                    (seccion_id, periodo, proveedor, factura_numero, factura_fecha, monto_total, observacion, cuadra, creado_por)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $seccionId,
                $periodo,
                textoCompra($_POST['sec_proveedor'] ?? '', 120),
                textoCompra($_POST['sec_numero'] ?? '', 60),
                fechaValidaCompra($_POST['sec_fecha'] ?? '') ? trim((string)$_POST['sec_fecha']) : null,
                $montoTotal,
                textoCompra($_POST['sec_observacion'] ?? '', 200),
                $cuadra,
                quienBorraPapelera(),
            ]);
            $facturaId = (int)$pdo->lastInsertId();

            $insDet = $pdo->prepare("INSERT INTO secciones_reparto_detalle (factura_id, sucursal, monto) VALUES (?, ?, ?)");
            foreach ($detalle as $d) $insDet->execute([$facturaId, $d['sucursal'], $d['monto']]);

            /* El documento queda guardado junto a los demás adjuntos. */
            $ruta = guardarArchivoCompra($_FILES['sec_archivo'] ?? null, $facturaId, 'reparto_' . $sec['clave'], 'reparto_' . $periodo);
            if ($ruta !== '') {
                $pdo->prepare("UPDATE secciones_reparto_facturas SET archivo = ? WHERE id = ?")->execute([$ruta, $facturaId]);
            }
            $pdo->commit();

            $flag = $cuadra ? 'sec_ok' : 'sec_descuadre';
            $redir = 'compras.php?panel=sec_' . rawurlencode((string)$sec['clave']);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $flag = 'error&m=' . rawurlencode($e->getMessage());
            $redir = 'compras.php';
        }
    }

    if ($accion === 'seccion_factura_eliminar') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            asegurarTablasSecciones($pdo);
            $st = $pdo->prepare("SELECT f.*, s.titulo, s.clave FROM secciones_reparto_facturas f INNER JOIN secciones_reparto s ON s.id = f.seccion_id WHERE f.id = ?");
            $st->execute([$id]);
            $fac = $st->fetch(PDO::FETCH_ASSOC);
            if (!$fac) throw new RuntimeException('Esa factura ya no existe.');
            $seGuardo = enviarAPapelera(
                $pdo, 'reparto', 'secciones_reparto_facturas', $id,
                trim((string)$fac['titulo']) . ' ' . trim((string)$fac['periodo']) . ' · ' . trim((string)$fac['factura_numero']),
                '',
                [['tabla' => 'secciones_reparto_detalle', 'columna' => 'factura_id']]
            );
            if (!$seGuardo) throw new RuntimeException('No se pudo enviar a la papelera.');
            $flag = 'sec_factura_eliminada';
            $redir = 'compras.php?panel=sec_' . rawurlencode((string)$fac['clave']);
        } catch (Throwable $e) {
            $flag = 'error&m=' . rawurlencode($e->getMessage());
            $redir = 'compras.php';
        }
    }

    // Conserva los filtros al volver.
    $extra = [];
    if (trim((string)($_POST['volver_q'] ?? '')) !== '')      $extra[] = 'q=' . rawurlencode(trim((string)$_POST['volver_q']));
    if (trim((string)($_POST['volver_estado'] ?? '')) !== '') $extra[] = 'estado=' . rawurlencode(trim((string)$_POST['volver_estado']));
    if ($flag !== '') $extra[] = 'ok=' . $flag;

    /* Algunos destinos ya llevan parámetros (la pestaña que hay que abrir),
       así que el separador depende de eso. */
    $separador = strpos($redir, '?') !== false ? '&' : '?';
    header('Location: ' . $redir . ($extra ? ($separador . implode('&', $extra)) : ''));
    exit;
}

/* ==========================================================
   MENSAJE DE RESULTADO
   ========================================================== */
$mensaje = '';
$tipoMensaje = 'ok';
$okFlag = trim((string)($_GET['ok'] ?? ''));
$mapaMensajes = [
    'creada'     => 'Compra registrada correctamente.',
    'actualizada'=> 'Compra actualizada correctamente.',
    'oc'         => 'Orden de compra asignada correctamente.',
    'estado'     => 'Estado actualizado correctamente.',
    'eliminada'  => 'Compra eliminada correctamente.',
    'stl_ok'        => 'Desglose Starlink guardado: cuadra con la factura.',
    'stl_descuadre' => 'Desglose Starlink guardado, pero el total NO cuadra con la factura. Revísalo.',
    'stl_eliminada' => 'Desglose Starlink enviado a la papelera (recuperable 30 días).',
    'licms_ok'        => 'Licencias Microsoft guardadas: el reparto cuadra con lo facturado.',
    'licms_descuadre' => 'Licencias Microsoft guardadas, pero el reparto NO cuadra con lo facturado. Revísalo.',
    'licms_eliminada' => 'Desglose de licencias enviado a la papelera (recuperable 30 días).',
    'sec_creada'    => 'Sección creada. Ya puedes cargarle su primera factura.',
    'sec_eliminada' => 'Sección enviada a la papelera con sus facturas (recuperable 30 días).',
    'sec_ok'        => 'Factura guardada: el reparto cuadra con el total.',
    'sec_descuadre' => 'Factura guardada, pero el reparto NO cuadra con el total. Revísalo.',
    'sec_factura_eliminada' => 'Factura enviada a la papelera (recuperable 30 días).',
];
if ($okFlag === 'error') {
    $mensaje = 'Error: ' . trim((string)($_GET['m'] ?? 'no se pudo completar la acción.'));
    $tipoMensaje = 'bad';
} elseif (isset($mapaMensajes[$okFlag])) {
    $mensaje = $mapaMensajes[$okFlag];
    if (in_array($okFlag, ['stl_descuadre', 'licms_descuadre', 'sec_descuadre'], true)) $tipoMensaje = 'bad';
}

/* ==========================================================
   STARLINK: importaciones guardadas
   ========================================================== */
asegurarTablasStarlink($pdo);
$periodoStl = trim((string)($_GET['periodo'] ?? ''));
$sqlStl = "SELECT * FROM starlink_cuentas";
$paramsStl = [];
if (preg_match('/^\d{4}-\d{2}$/', $periodoStl)) {
    $sqlStl .= " WHERE periodo = ?";
    $paramsStl[] = $periodoStl;
}
$sqlStl .= " ORDER BY fecha_recibo DESC, id DESC";
$stStl = $pdo->prepare($sqlStl);
$stStl->execute($paramsStl);
$cuentasStl = $stStl->fetchAll(PDO::FETCH_ASSOC);

/* El desglose se recalcula desde las líneas guardadas. */
$desgloseStl = [];
foreach ($cuentasStl as $cuentaStl) {
    $desgloseStl[(int)$cuentaStl['id']] = desgloseGuardadoStarlink($pdo, (int)$cuentaStl['id']);
}
$periodosStl = $pdo->query("SELECT DISTINCT periodo FROM starlink_cuentas WHERE periodo IS NOT NULL ORDER BY periodo DESC")->fetchAll(PDO::FETCH_COLUMN);
/* Nombres vistos en recibos anteriores, no el maestro de sucursales: en la
   cuenta Starlink hay antenas que son casas del dueño. */
$sucursalesStl = nombresConocidosStarlink($pdo);

/* ==========================================================
   LICENCIAS MICROSOFT: importaciones guardadas
   ========================================================== */
asegurarTablasLicenciasMs($pdo);
$periodoLic = trim((string)($_GET['periodo_lic'] ?? ''));
$sqlLic = "SELECT p.*,
               (SELECT COUNT(*) FROM licencias_ms_suscripciones s WHERE s.periodo_id = p.id) AS n_suscripciones
            FROM licencias_ms_periodos p";
$paramsLic = [];
if (preg_match('/^\d{4}-\d{2}$/', $periodoLic)) {
    $sqlLic .= " WHERE p.periodo = ?";
    $paramsLic[] = $periodoLic;
}
$sqlLic .= " ORDER BY p.periodo DESC, p.id DESC";
$stLic = $pdo->prepare($sqlLic);
$stLic->execute($paramsLic);
$periodosLicGuardados = $stLic->fetchAll(PDO::FETCH_ASSOC);

/* El desglose se recalcula desde lo guardado, no se repite en la base. */
$desgloseLic = [];
foreach ($periodosLicGuardados as $pLic) {
    $desgloseLic[(int)$pLic['id']] = desgloseGuardadoLicenciasMs($pdo, (int)$pLic['id']);
}
$mesesLic = $pdo->query("SELECT DISTINCT periodo FROM licencias_ms_periodos WHERE periodo IS NOT NULL ORDER BY periodo DESC")->fetchAll(PDO::FETCH_COLUMN);
$catalogoLicPagina = catalogoLicenciasMs($pdo);
$sucursalesLic = sucursalesConocidasLicenciasMs($pdo);

/* ==========================================================
   SECCIONES CREADAS DESDE LA PÁGINA
   ========================================================== */
asegurarTablasSecciones($pdo);
$seccionesCreadas = seccionesReparto($pdo);
$sucursalesReparto = sucursalesParaReparto($pdo);
$personasSucursal = personasPorSucursalSeccion($pdo);
$iconosDisponibles = iconosSeccion();
foreach ($seccionesCreadas as $i => $sec) {
    $periodoSec = trim((string)($_GET['periodo_' . $sec['clave']] ?? ''));
    $seccionesCreadas[$i]['periodo_filtro'] = $periodoSec;
    $seccionesCreadas[$i]['facturas'] = facturasSeccion($pdo, (int)$sec['id'], $periodoSec);
    $seccionesCreadas[$i]['periodos'] = periodosSeccion($pdo, (int)$sec['id']);
    $seccionesCreadas[$i]['resumen'] = resumenSeccion($seccionesCreadas[$i]['facturas']);
}

/* ==========================================================
   LISTADO Y FILTROS
   ========================================================== */
$q = trim((string)($_GET['q'] ?? ''));
$estadoFiltro = trim((string)($_GET['estado'] ?? ''));
$where = [];
$params = [];

if ($q !== '') {
    $where[] = "(detalle LIKE ? OR proveedor LIKE ? OR numero_oc LIKE ? OR sucursal LIKE ? OR solicitante LIKE ? OR observaciones LIKE ?)";
    $like = '%' . $q . '%';
    $params = array_merge($params, [$like, $like, $like, $like, $like, $like]);
}
if ($estadoFiltro !== '' && isset($ESTADOS_COMPRA[$estadoFiltro])) {
    $where[] = "estado = ?";
    $params[] = $estadoFiltro;
}

$sqlWhere = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
$stmt = $pdo->prepare("
    SELECT * FROM compras_ti
    $sqlWhere
    ORDER BY (estado = 'pendiente_oc') DESC, COALESCE(fecha_cotizacion, creado_en) DESC, id DESC
");
$stmt->execute($params);
$compras = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Artículos de cada compra, para poder editarlos y mostrarlos.
$itemsPorCompra = [];
if ($compras) {
    $ids = array_map(function ($c) { return (int)$c['id']; }, $compras);
    $marcas = implode(',', array_fill(0, count($ids), '?'));
    $stmtIt = $pdo->prepare("SELECT * FROM compras_items WHERE compra_id IN ($marcas) ORDER BY compra_id ASC, orden ASC, id ASC");
    $stmtIt->execute($ids);
    foreach ($stmtIt->fetchAll(PDO::FETCH_ASSOC) as $it) {
        $itemsPorCompra[(int)$it['compra_id']][] = $it;
    }
}

/* Compras cargadas antes de que existieran los artículos: se arma la lista a
   partir del texto del detalle, para no perderlo al editarlas. */
function itemsDesdeDetalleAntiguo(string $detalle, string $sucursal): array {
    $items = [];
    foreach (preg_split('/\r\n|\r|\n/', $detalle) as $linea) {
        $linea = trim($linea);
        if ($linea === '') continue;
        $cantidad = 1;
        if (preg_match('/^(\d{1,4})\s*x\s*(.+)$/iu', $linea, $m)) {
            $cantidad = max(1, (int)$m[1]);
            $linea = trim($m[2]);
        }
        $items[] = [
            'cantidad' => $cantidad, 'descripcion' => $linea, 'precio' => '',
            'sucursal' => $sucursal, 'motivo' => '', 'usuario_final' => '',
        ];
    }
    return $items;
}

// Áreas disponibles, tomadas de los usuarios ya registrados.
$areasLista = [];
try {
    $areasLista = $pdo->query("SELECT DISTINCT area FROM usuarios WHERE TRIM(COALESCE(area,'')) <> '' ORDER BY area ASC")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {}

// Misma lista y mismo orden que usa el resto del sistema (mapa.php, registro de datos).
$sucursalesLista = [
    'Arica', 'Iquique', 'Antofagasta', 'Calama', 'Copiapo', 'La Serena', 'Salamanca',
    'Los Andes', 'Viña del mar', 'Casa Matriz', 'Sala de Ventas', 'Quilicura', 'Valle Grande',
    'Rancagua', 'Talca', 'Concepcion', 'Los Angeles', 'Temuco', 'Puerto Montt', 'Punta Arenas',
    'Peru', 'Uruguay', 'Externo', 'Grupo'
];

$puedeEditar = esAdmin();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Control de compras - Soporte IT</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/estilos.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root{--yellow:#ffc107;--black:#111;--bg:#f4f5f7;--line:#e5e7eb;--green:#16a34a;--red:#dc3545;}
        *{box-sizing:border-box}
        body{margin:0;background:var(--bg);color:#111;font-family:Arial,Helvetica,sans-serif;overflow:hidden}
        .main-content{height:100vh;background:var(--bg);display:flex;flex-direction:column;overflow:hidden}
        .content{height:100vh;overflow-y:auto;overflow-x:hidden;padding:24px 32px 42px}
        .alerta{margin:0 0 16px;background:#fff;border:1px solid #d1fae5;border-left:6px solid var(--green);border-radius:8px;padding:12px 15px;font-weight:900;color:#065f46;box-shadow:0 5px 14px rgba(0,0,0,.04)}
        .alerta.bad{border-color:#fecaca;border-left-color:var(--red);color:#991b1b}
        .maestro{background:#fff;border:1px solid var(--line);border-radius:8px;box-shadow:0 6px 18px rgba(0,0,0,.04);overflow:hidden}
        .maestro-head{min-height:62px;background:#111;color:#fff;border-top:5px solid var(--yellow);display:flex;align-items:center;justify-content:space-between;gap:16px;padding:14px 18px}
        .maestro-title h2{margin:0;font-size:18px;text-transform:uppercase;font-weight:900;display:flex;gap:10px;align-items:center}
        .maestro-title span{display:block;margin-top:4px;font-size:12px;color:#d1d5db;font-weight:800}
        .toolbar{padding:16px 18px;background:#fff;border-bottom:1px solid var(--line)}
        .filters{display:grid;grid-template-columns:minmax(240px,1fr) minmax(160px,200px) auto auto;gap:10px;align-items:end}
        label{display:block;font-size:10px;font-weight:900;text-transform:uppercase;color:#555;margin-bottom:7px}
        .form-control{width:100%;height:42px;border:1px solid #d1d5db;border-radius:8px;padding:0 12px;font-weight:800;background:#fff;color:#111;outline:none}
        textarea.form-control{height:80px;padding:11px 12px;resize:vertical}
        .form-control:focus{border-color:var(--yellow);box-shadow:0 0 0 3px rgba(255,193,7,.14)}
        .btn{height:38px;border:0;border-radius:8px;padding:0 13px;font-weight:900;text-transform:uppercase;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:7px;font-size:11px;white-space:nowrap}
        .btn.icon-btn{width:34px;height:32px;padding:0;border-radius:7px}
        .btn.sm{height:30px;font-size:10px;padding:0 10px}
        .btn.yellow{background:var(--yellow);color:#111}.btn.dark{background:#111;color:#fff}.btn.red{background:var(--red);color:#fff}.btn.gray{background:#e5e7eb;color:#111}.btn.blue{background:#2563eb;color:#fff}
        .table-wrap{overflow-x:auto;overflow-y:visible}
        table{width:100%;border-collapse:collapse;min-width:1080px}
        th,td{padding:13px 14px;border-bottom:1px solid #eee;text-align:left;vertical-align:middle;font-size:13px}
        th{background:#fafafa;color:#555;text-transform:uppercase;font-size:10px;font-weight:900;letter-spacing:.35px}
        td{font-weight:800;color:#222}
        tr:hover td{background:#fffdf5}
        tr.fila-pendiente td{background:#fffaf0}
        tr.fila-pendiente:hover td{background:#fff5e0}
        tr.fila-anulada td{opacity:.55}
        .mono{font-family:Consolas,monospace;font-weight:900}
        .muted{color:#777;font-weight:700}
        .badge{display:inline-flex;align-items:center;justify-content:center;border-radius:999px;padding:6px 10px;font-size:10px;font-weight:900;text-transform:uppercase;white-space:nowrap}
        .badge.pendiente_oc{background:#fee2e2;color:#b91c1c;border:1px solid #fecaca}
        .badge.con_oc{background:#dbeafe;color:#1d4ed8;border:1px solid #bfdbfe}
        .badge.recibida{background:#dcfce7;color:#15803d;border:1px solid #86efac}
        .badge.anulada{background:#e5e7eb;color:#4b5563;border:1px solid #d1d5db}
        .file-pill{display:inline-flex;align-items:center;gap:5px;background:#f3f4f6;border:1px solid #d1d5db;border-radius:999px;padding:4px 9px;font-size:10px;font-weight:900;text-decoration:none;color:#111;margin:2px 3px 2px 0}
        .file-pill:hover{background:#fff8df;border-color:var(--yellow)}
        .file-pill.falta{background:#fff;border-style:dashed;color:#9ca3af}
        .actions-col{width:130px;text-align:center}
        .actions-cell{text-align:center;white-space:nowrap}
        .empty{padding:42px 28px;text-align:center;color:#666;font-weight:900}
        .modal-backdrop{position:fixed;inset:0;background:rgba(0,0,0,.58);z-index:3000;display:none;align-items:center;justify-content:center;padding:24px}
        .modal-backdrop.open{display:flex}
        .modal{width:min(1180px,100%);max-height:92vh;overflow:auto;background:#fff;border-radius:8px;box-shadow:0 24px 70px rgba(0,0,0,.35)}
        .items-wrap{overflow-x:auto;border:1px solid var(--line);border-radius:8px}
        .items-tabla{width:100%;border-collapse:collapse;min-width:940px}
        .items-tabla th{background:#fafafa;color:#555;text-transform:uppercase;font-size:9px;font-weight:900;padding:8px 6px;text-align:left;border-bottom:1px solid var(--line)}
        .items-tabla td{padding:5px 6px;border-bottom:1px solid #f1f1f1;vertical-align:middle}
        .items-tabla .form-control{height:34px;font-size:11px;padding:0 8px}
        .items-tabla select.form-control{padding:0 4px}
        .item-quitar{width:28px;height:28px;border:0;border-radius:6px;background:#fee2e2;color:#dc2626;cursor:pointer;font-size:10px}
        .maestro-add-item{border:1px dashed var(--yellow);background:#fffdf3;color:#8b6510;border-radius:8px;padding:8px 12px;font-size:10px;font-weight:900;text-transform:uppercase;cursor:pointer}
        .items-pie{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-top:8px;flex-wrap:wrap}
        .items-totales{display:flex;gap:22px;align-items:flex-end;flex-wrap:wrap}
        .items-totales div{text-align:right}
        .items-totales span{display:block;font-size:9px;font-weight:900;text-transform:uppercase;color:#777;letter-spacing:.3px}
        .items-totales b{display:block;font-size:14px;color:#111;margin-top:2px}
        .items-totales .con-iva b{font-size:18px;border-top:2px solid var(--yellow);padding-top:3px}
        .modal-head{min-height:58px;background:#111;color:#fff;border-top:5px solid var(--yellow);display:flex;align-items:center;justify-content:space-between;gap:12px;padding:10px 18px}
        .modal-head h3{margin:0;font-size:16px;text-transform:uppercase;font-weight:900;display:flex;gap:9px;align-items:center}
        .modal-body{padding:18px}
        .form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
        .form-grid .full{grid-column:1/-1}
        .form-actions{display:flex;align-items:center;justify-content:flex-end;gap:10px;margin-top:16px}
        .form-actions .delete-btn{margin-right:auto}
        .hint{margin:6px 0 0;font-size:11px;font-weight:800;color:#777}
        textarea.detalle-lista{height:104px;line-height:1.45}
        .detalle-items{margin:0;padding-left:16px}
        .detalle-items li{margin:0 0 2px;font-weight:800;color:#222;line-height:1.35}
/* El recuadro donde se sueltan todos los archivos del mes juntos. */
.lic-soltar{border:2px dashed #d9c26a;border-radius:12px;background:#fffdf3;padding:14px 16px;margin-bottom:6px;transition:background .15s,border-color .15s}
.lic-soltar.encima{background:#fff6d6;border-color:var(--yellow)}
.lic-soltar-cara{display:flex;align-items:center;gap:14px;flex-wrap:wrap}
.lic-soltar-cara > i{font-size:26px;color:#c79a06;flex:0 0 auto}
.lic-soltar-cara > div{flex:1;min-width:220px}
.lic-soltar-cara b{display:block;font-size:13px;color:#111}
.lic-soltar-cara span{display:block;font-size:11.5px;color:#5b6675;margin-top:3px;line-height:1.45}
.lic-soltar-est{font-weight:900;font-size:10.5px;text-transform:uppercase;letter-spacing:.3px;padding:2px 7px;border-radius:20px;white-space:nowrap}
.lic-soltar-est.bien{background:#e5f6ec;color:#1c7a41}
.lic-soltar-est.ojo{background:#fff4d6;color:#8a6100}
.lic-soltar-est.fuera{background:#eceff2;color:#5b6675}
        .paso-num{display:inline-flex;align-items:center;justify-content:center;width:17px;height:17px;border-radius:50%;background:var(--yellow);color:#111;font-size:10px;margin-right:6px}
        .paso-uno{border:2px dashed var(--yellow);background:#fffdf2;border-radius:8px;padding:14px}
        .paso-uno.listo{border-style:solid;border-color:var(--green);background:#f3fbf6}
        .paso-aviso{margin:12px 0 0;padding:10px 12px;background:#f3f4f6;border-radius:8px;color:#4b5563;font-size:11px;font-weight:900;display:flex;align-items:center;gap:8px}
        .paso-aviso.oculto{display:none}
        .campos-bloqueables{border:0;padding:0;margin:14px 0 0;min-width:0}
        .campos-bloqueables[disabled]{opacity:.45;filter:grayscale(.4)}
        .campos-bloqueables[disabled] .form-control{background:#f3f4f6;cursor:not-allowed}
        .btn[disabled]{opacity:.45;cursor:not-allowed}
        body.solo-lectura .admin-only{display:none!important}

        /* ---- Starlink ---- */
        .badge.stl-mal{background:#fee2e2;color:#b91c1c;border:1px solid #fecaca}
        tr.stl-detalle td{background:#f8f9fb;padding:12px 16px}
        .stl-tabla{width:100%;border-collapse:collapse;min-width:0;background:#fff;border:1px solid var(--line);border-radius:8px;overflow:hidden}
        .stl-tabla th{background:#f6f7f9;font-size:9px;padding:7px 11px}
        .stl-tabla td{padding:7px 11px;font-size:12px;border-bottom:1px solid #f1f1f1}
        .stl-tabla tr:hover td{background:#fffdf5}
        .stl-tabla tr.stl-total td{background:#fffdf2;border-top:2px solid var(--yellow);border-bottom:0;font-weight:900}
        .stl-tabla tr.stl-total:hover td{background:#fffdf2}
        .stl-conc{margin-top:14px;border:2px solid #d1d5db;background:#f3f4f6;color:#4b5563;border-radius:8px;padding:12px 15px;display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;font-size:12px;font-weight:900}
        .stl-conc.ok{background:#f3fbf6;border-color:var(--green);color:#15803d}
        .stl-conc.mal{background:#fef2f2;border-color:var(--red);color:#b91c1c}
        .stl-conc .stl-cifras{display:flex;gap:20px;flex-wrap:wrap}
        .stl-conc .stl-cifras div{text-align:right}
        .stl-conc .stl-cifras span{display:block;font-size:9px;text-transform:uppercase;letter-spacing:.3px;opacity:.75}
        .stl-conc .stl-cifras b{display:block;font-size:15px;margin-top:2px}
        .stl-pendientes{margin-top:14px;border:2px solid var(--red);background:#fff7f7;border-radius:8px;padding:13px 15px}
        .stl-pendientes.oculto{display:none}
        .oculto{display:none!important}
        .pestanas{display:flex;gap:8px;margin:0 0 16px;flex-wrap:wrap}
        .pestana{display:inline-flex;align-items:center;gap:9px;border:1px solid var(--line);background:#fff;color:#475569;border-radius:8px;padding:11px 17px;font-size:12px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;cursor:pointer;box-shadow:0 3px 10px rgba(0,0,0,.04);transition:.15s ease}
        .pestana i{color:#94a3b8}
        .pestana b{background:#f1f5f9;color:#334155;border-radius:999px;padding:2px 9px;font-size:11px}
        .pestana:hover{border-color:var(--yellow);color:#111}
        .pestana.activa{background:#111;color:var(--yellow);border-color:#111}
        .pestana.activa i{color:var(--yellow)}
        .pestana.activa b{background:var(--yellow);color:#111}
        /* La vista previa del modal se ve igual que una pestaña pero NO lleva
           la clase .pestana, para que no se cuente como una de verdad. */
        .pestana-previa{display:inline-flex;align-items:center;gap:9px;border:1px solid #111;background:#111;color:var(--yellow);border-radius:8px;padding:11px 17px;font-size:12px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;cursor:default}
        .pestana-previa b{background:var(--yellow);color:#111;border-radius:999px;padding:2px 9px;font-size:11px}
        .pestana.crear{border-style:dashed;border-color:#cbd5e1;color:#64748b}
        .pestana.crear:hover{border-color:var(--yellow);border-style:solid;color:#111;background:#fffdf3}
        .pestana-ayuda{margin:-6px 0 16px;padding:0 2px;font-size:12px;font-weight:800;color:#64748b}
        .pestana-ayuda:empty{display:none}
        .panel-compras{display:none}
        .panel-compras.abierto{display:block}
        @media(max-width:820px){.pestanas{flex-direction:column}.pestana{width:100%;justify-content:flex-start}}
        .stl-pendientes h4{margin:0 0 4px;font-size:12px;font-weight:900;color:#b91c1c;text-transform:uppercase;display:flex;align-items:center;gap:7px}
        .stl-pendientes .hint{margin:0 0 10px}
        .stl-kit{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:10px;align-items:center;margin-top:7px}
        .stl-kit .mono{font-size:11px;color:#111;word-break:break-all}
        /* La grilla de centros de costo: compacta, como las demas del sistema. */
        #ccTabla{width:100%;min-width:0;border-collapse:collapse;font-size:11px;table-layout:fixed}
        #ccTabla thead th{position:sticky;top:0;z-index:2;background:#111;color:#fff;font-size:10px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;height:30px;padding:0 8px;text-align:left;white-space:nowrap}
        #ccTabla tbody td{height:26px;padding:3px 8px;border-bottom:1px solid #eee;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:700;color:#222}
        #ccTabla tbody tr:hover td{background:#fffdf3}
        #ccTabla th.cc-val,#ccTabla td.cc-val{text-align:right;width:82px;font-variant-numeric:tabular-nums}
        #ccTabla th.cc-centro,#ccTabla td.cc-centro{width:230px;overflow:visible}
        #ccTabla input.cc-input{width:100%;height:22px;border:1px solid #d7dee6;border-radius:4px;padding:0 6px;font-size:11px;font-weight:800;color:#111;background:#fff}
        #ccTabla input.cc-input:focus{outline:none;border-color:#ffc107;box-shadow:0 0 0 2px #ffe89a}
        /* Amarillo el que no tiene centro, para que salte a la vista cual falta. */
        #ccTabla tr.cc-sin input.cc-input{border-color:#f0d68a;background:#fff9e6}
        #ccTabla tr.cc-tocado td{background:#fffbea}
        .cc-vacio{padding:18px;text-align:center;color:#777;font-weight:800}
        .cc-barra{display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin:12px 0 8px}
        .cc-barra label{display:flex;align-items:center;gap:6px;font-size:11px;font-weight:800;color:#333;margin:0;cursor:pointer}
        .cc-barra input[type=search]{height:32px;width:220px;font-size:12px}
        .cc-barra .cc-resumen{font-size:11px;font-weight:800;color:#555;margin-left:auto}
        .cc-tabla-wrap{max-height:52vh;overflow:auto;border:1px solid var(--line);border-radius:8px}

        @media(max-width:820px){.content{padding:16px}.maestro-head{align-items:flex-start;flex-direction:column}.filters{grid-template-columns:1fr}.form-grid{grid-template-columns:1fr}.form-actions{justify-content:stretch;flex-direction:column}.btn{width:100%}}
    </style>
</head>
<body class="<?= $puedeEditar ? 'modo-admin' : 'solo-lectura' ?>">
<?php include 'sidebar.php'; ?>

<main class="main-content">
    <section class="content">
        <?php if ($mensaje !== ''): ?>
            <div class="alerta <?= h($tipoMensaje) ?>"><?= h($mensaje) ?></div>
        <?php endif; ?>

        <?php
        /* ==========================================================
           LAS PESTAÑAS DE LA PÁGINA

           Cada sección larga se muestra de a una. Para AGREGAR UNA SECCIÓN
           NUEVA solo hay que hacer dos cosas:

             1. Sumar una entrada acá abajo.
             2. Envolver la sección en:
                  <section class="maestro panel-compras" data-panel="LA CLAVE">

           Nada más: los botones, el orden, el contador, la ayuda y qué
           pestaña se abre después de guardar salen todos de esta lista.

             clave     -> el data-panel de la sección
             titulo    -> lo que dice el botón
             icono     -> ícono de Font Awesome
             cantidad  -> el número del botón (cuántos registros hay)
             ayuda     -> una línea en palabras simples, para quien no sepa
                          de qué se trata la sección
             flags     -> mensajes de guardado que deben abrir esta pestaña
                          ('stl_' abre con stl_ok, stl_descuadre, etc.)
             params    -> parámetros de la URL que también la abren, como los
                          filtros de período
           ========================================================== */
        $panelesCompras = [
            'compras' => [
                'titulo' => 'Control de compras',
                'icono' => 'fa-cart-shopping',
                'cantidad' => count($compras),
                'ayuda' => 'Las compras del mes con su cotización y su orden de compra.',
                'flags' => ['creada', 'actualizada', 'oc', 'estado', 'eliminada'],
                'params' => ['q', 'estado'],
            ],
            'starlink' => [
                'titulo' => 'Starlink',
                'icono' => 'fa-satellite-dish',
                'cantidad' => count($cuentasStl),
                'ayuda' => 'Reparte la cuenta de Starlink entre las sucursales, leyendo el recibo.',
                'flags' => ['stl_'],
                'params' => ['periodo'],
            ],
            'licencias' => [
                'titulo' => 'Licencias Microsoft',
                'icono' => 'fa-id-badge',
                'cantidad' => count($periodosLicGuardados),
                'ayuda' => 'Reparte las facturas de licencias por sucursal, área y usuario.',
                'flags' => ['licms_'],
                'params' => ['periodo_lic'],
            ],
        ];

        /* Las secciones que se crearon desde la página se suman solas a las
           pestañas: no hay nada escrito a mano para ellas. */
        foreach ($seccionesCreadas as $sec) {
            $panelesCompras['sec_' . $sec['clave']] = [
                'titulo' => (string)$sec['titulo'],
                'icono' => (string)$sec['icono'],
                'cantidad' => count($sec['facturas']),
                'ayuda' => (string)($sec['ayuda'] ?? ''),
                'flags' => [],
                'params' => ['periodo_' . $sec['clave']],
                'creada' => true,
            ];
        }

        /* Qué pestaña se abre: manda lo que se acabó de guardar, después un
           filtro en la URL, y si no hay nada de eso, la primera. */
        $panelInicial = (string)array_key_first($panelesCompras);
        $panelPedido = trim((string)($_GET['panel'] ?? ''));
        if ($panelPedido !== '' && isset($panelesCompras[$panelPedido])) {
            $panelInicial = $panelPedido;
        } else {
            foreach ($panelesCompras as $clave => $panel) {
                foreach (($panel['flags'] ?? []) as $flag) {
                    if ($okFlag !== '' && strpos($okFlag, $flag) === 0) { $panelInicial = $clave; break 2; }
                }
                foreach (($panel['params'] ?? []) as $param) {
                    if (trim((string)($_GET[$param] ?? '')) !== '') { $panelInicial = $clave; break 2; }
                }
            }
        }
        ?>
        <nav class="pestanas" id="pestanasCompras" data-inicial="<?= h($panelInicial) ?>">
            <?php foreach ($panelesCompras as $clave => $panel): ?>
                <button type="button" class="pestana" data-panel="<?= h($clave) ?>"
                    data-ayuda="<?= h($panel['ayuda'] ?? '') ?>"
                    title="<?= h($panel['ayuda'] ?? '') ?>"
                    onclick="mostrarPanelCompras('<?= h($clave) ?>')">
                    <i class="fas <?= h($panel['icono'] ?? 'fa-folder') ?>"></i> <?= h($panel['titulo']) ?>
                    <b><?= (int)($panel['cantidad'] ?? 0) ?></b>
                </button>
            <?php endforeach; ?>
            <?php if ($puedeEditar): ?>
                <button type="button" class="pestana crear admin-only" title="Crear una sección nueva para repartir otra factura entre las sucursales"
                    onclick="abrirModalSeccion()"><i class="fas fa-plus"></i> Crear sección</button>
            <?php endif; ?>
        </nav>
        <p class="pestana-ayuda" id="pestanaAyuda"></p>

        <section class="maestro panel-compras" data-panel="compras">
            <div class="maestro-head">
                <div class="maestro-title">
                    <h2><i class="fas fa-cart-shopping"></i> Control de compras</h2>
                    <span><?= count($compras) ?> resultado(s)<?= $estadoFiltro !== '' && isset($ESTADOS_COMPRA[$estadoFiltro]) ? ' · ' . h($ESTADOS_COMPRA[$estadoFiltro]) : '' ?></span>
                </div>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                    <form method="GET" action="exportar_compras.php" target="_blank" style="display:flex;align-items:center;gap:6px">
                        <input class="form-control" type="month" name="mes" value="<?= h(date('Y-m')) ?>" style="height:38px;width:150px" title="Mes a informar">
                        <button type="submit" class="btn dark" title="Descargar el detalle del mes en Excel"><i class="fas fa-file-excel"></i> Excel del mes</button>
                    </form>
                    <?php if ($puedeEditar): ?>
                        <button type="button" class="btn yellow admin-only" onclick="abrirNuevaCompra()"><i class="fas fa-plus"></i> Nueva compra</button>
                    <?php endif; ?>
                </div>
            </div>

            <div class="toolbar">
                <form method="GET" class="filters">
                    <div>
                        <label>Buscar</label>
                        <input class="form-control" type="text" name="q" value="<?= h($q) ?>" placeholder="Detalle, proveedor, N° OC, sucursal o solicitante...">
                    </div>
                    <div>
                        <label>Estado</label>
                        <select class="form-control" name="estado">
                            <option value="">Todos</option>
                            <?php foreach ($ESTADOS_COMPRA as $clave => $texto): ?>
                                <option value="<?= h($clave) ?>" <?= $estadoFiltro === $clave ? 'selected' : '' ?>><?= h($texto) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn dark"><i class="fas fa-search"></i> Filtrar</button>
                    <a class="btn gray" href="compras.php"><i class="fas fa-rotate-left"></i> Limpiar</a>
                </form>
            </div>

            <div class="table-wrap">
                <?php if (!$compras): ?>
                    <div class="empty">No hay compras registradas con este filtro.</div>
                <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>Detalle</th>
                            <th>Proveedor</th>
                            <th>Monto</th>
                            <th>Destino</th>
                            <th>Cotización</th>
                            <th>N° OC</th>
                            <th>Estado</th>
                            <th>Documentos</th>
                            <?php if ($puedeEditar): ?><th class="actions-col"></th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($compras as $compra):
                        $estadoCompra = (string)($compra['estado'] ?? 'pendiente_oc');
                        $jsonEdit = [
                            'id'               => (int)$compra['id'],
                            'items'            => (function () use ($compra, $itemsPorCompra) {
                                $guardados = $itemsPorCompra[(int)$compra['id']] ?? [];
                                if ($guardados) {
                                    return array_map(function ($it) {
                                        return [
                                            'cantidad'      => (int)$it['cantidad'],
                                            'descripcion'   => $it['descripcion'] ?? '',
                                            'precio'        => ($it['precio'] !== null && $it['precio'] !== '') ? (string)(int)round((float)$it['precio']) : '',
                                            'sucursal'      => $it['sucursal'] ?? '',
                                            'motivo'        => $it['motivo'] ?? '',
                                            'usuario_final' => $it['usuario_final'] ?? '',
                                        ];
                                    }, $guardados);
                                }
                                // Compra anterior a los artículos: se reconstruye desde el detalle.
                                return itemsDesdeDetalleAntiguo((string)($compra['detalle'] ?? ''), (string)($compra['sucursal'] ?? ''));
                            })(),
                            'proveedor'        => $compra['proveedor'] ?? '',
                            'monto'            => ($compra['monto'] !== null && $compra['monto'] !== '') ? (string)(int)round((float)$compra['monto']) : '',
                            'sucursal'         => $compra['sucursal'] ?? '',
                            'solicitante'      => $compra['solicitante'] ?? '',
                            'fecha_cotizacion' => fechaInputCompra($compra['fecha_cotizacion'] ?? ''),
                            'observaciones'    => $compra['observaciones'] ?? '',
                            'tiene_cotizacion' => trim((string)($compra['archivo_cotizacion'] ?? '')) !== '',
                        ];
                        $jsonOc = [
                            'id'        => (int)$compra['id'],
                            'detalle'   => $compra['detalle'] ?? '',
                            'numero_oc' => $compra['numero_oc'] ?? '',
                            'fecha_oc'  => fechaInputCompra($compra['fecha_oc'] ?? ''),
                            'tiene_oc'  => trim((string)($compra['archivo_oc'] ?? '')) !== '',
                        ];
                        $claseFila = $estadoCompra === 'pendiente_oc' ? 'fila-pendiente' : ($estadoCompra === 'anulada' ? 'fila-anulada' : '');
                    ?>
                        <tr class="<?= h($claseFila) ?>">
                            <td>
                                <?php
                                    $lineasDetalle = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string)($compra['detalle'] ?? ''))), function ($l) { return $l !== ''; }));
                                    $primeras = array_slice($lineasDetalle, 0, 3);
                                    $sobran = max(0, count($lineasDetalle) - count($primeras));
                                ?>
                                <?php if (count($lineasDetalle) > 1): ?>
                                    <ul class="detalle-items" title="<?= h(implode(' · ', $lineasDetalle)) ?>">
                                        <?php foreach ($primeras as $li): ?><li><?= h($li) ?></li><?php endforeach; ?>
                                    </ul>
                                    <?php if ($sobran > 0): ?>
                                        <div class="muted" style="font-size:11px;margin-top:2px;">+<?= (int)$sobran ?> producto<?= $sobran === 1 ? '' : 's' ?> más</div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <?= h($compra['detalle']) ?>
                                <?php endif; ?>
                                <?php if (trim((string)($compra['solicitante'] ?? '')) !== ''): ?>
                                    <div class="muted" style="font-size:11px;margin-top:3px;">Pide: <?= h($compra['solicitante']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?= h(trim((string)($compra['proveedor'] ?? '')) !== '' ? $compra['proveedor'] : 'Sin proveedor') ?></td>
                            <td class="mono"><?= h(moneyCompra($compra['monto'])) ?></td>
                            <td>
                                <?= h(trim((string)($compra['sucursal'] ?? '')) !== '' ? $compra['sucursal'] : 'Sin sucursal') ?>
                            </td>
                            <td class="muted"><?= h(fechaCompra($compra['fecha_cotizacion'])) ?></td>
                            <td class="mono">
                                <?php if (trim((string)($compra['numero_oc'] ?? '')) !== ''): ?>
                                    <?= h($compra['numero_oc']) ?>
                                    <div class="muted" style="font-size:11px;margin-top:3px;"><?= h(fechaCompra($compra['fecha_oc'], '')) ?></div>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge <?= h($estadoCompra) ?>"><?= h($ESTADOS_COMPRA[$estadoCompra] ?? $estadoCompra) ?></span></td>
                            <td>
                                <?php if (trim((string)($compra['archivo_cotizacion'] ?? '')) !== ''): ?>
                                    <a class="file-pill" href="descargar_compra.php?id=<?= (int)$compra['id'] ?>&amp;tipo=cotizacion" target="_blank" rel="noopener"><i class="fas fa-file-invoice"></i> Cotización</a>
                                <?php else: ?>
                                    <span class="file-pill falta"><i class="fas fa-file-circle-xmark"></i> Sin cotización</span>
                                <?php endif; ?>
                                <?php if (trim((string)($compra['archivo_oc'] ?? '')) !== ''): ?>
                                    <a class="file-pill" href="descargar_compra.php?id=<?= (int)$compra['id'] ?>&amp;tipo=oc" target="_blank" rel="noopener"><i class="fas fa-file-contract"></i> OC</a>
                                <?php endif; ?>
                            </td>
                            <?php if ($puedeEditar): ?>
                                <td class="actions-cell">
                                    <button type="button" class="btn blue sm" title="Asignar orden de compra"
                                        data-oc='<?= h(json_encode($jsonOc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_APOS)) ?>'
                                        onclick="abrirAsignarOc(this)"><i class="fas fa-file-signature"></i> OC</button>
                                    <button type="button" class="btn yellow icon-btn" title="Editar compra"
                                        data-record='<?= h(json_encode($jsonEdit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_APOS)) ?>'
                                        onclick="editarCompra(this)"><i class="fas fa-pen"></i></button>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
        </section>

        <?php /* ==========================================================
                 STARLINK: el desglose por antena que antes se hacía a mano
                 ========================================================== */ ?>
        <section class="maestro panel-compras" data-panel="starlink" id="seccionStarlink">
            <div class="maestro-head">
                <div class="maestro-title">
                    <h2><i class="fas fa-satellite-dish"></i> Starlink · desglose del recibo</h2>
                    <span><?= count($cuentasStl) ?> mes(es) importado(s)<?= $periodoStl !== '' ? ' · ' . h($periodoStl) : '' ?></span>
                </div>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                    <?php if ($periodosStl): ?>
                        <form method="GET" style="display:flex;align-items:center;gap:6px">
                            <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= h($q) ?>"><?php endif; ?>
                            <?php if ($estadoFiltro !== ''): ?><input type="hidden" name="estado" value="<?= h($estadoFiltro) ?>"><?php endif; ?>
                            <select class="form-control" name="periodo" style="height:38px;width:150px" onchange="this.form.submit()" title="Filtrar por período">
                                <option value="">Todos los meses</option>
                                <?php foreach ($periodosStl as $per): ?>
                                    <option value="<?= h($per) ?>" <?= $periodoStl === $per ? 'selected' : '' ?>><?= h($per) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                    <?php endif; ?>
                    <?php if ($puedeEditar): ?>
                        <button type="button" class="btn yellow admin-only" onclick="abrirModalStarlink()"><i class="fas fa-plus"></i> Nueva cuenta Starlink</button>
                    <?php endif; ?>
                </div>
            </div>

            <div class="table-wrap">
                <?php if (!$cuentasStl): ?>
                    <div class="empty">
                        Sin desgloses importados. Sube el recibo de la cuenta Starlink y la factura del proveedor:
                        el sistema agrupa el gasto por sucursal y comprueba que cuadre.
                    </div>
                <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>Período</th>
                            <th>N° factura</th>
                            <th>Fecha FC</th>
                            <th>Antenas</th>
                            <th>Total desglose</th>
                            <th>Facturado</th>
                            <th>Cuadra</th>
                            <th>Documentos</th>
                            <?php if ($puedeEditar): ?><th class="actions-col"></th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($cuentasStl as $cuentaStl):
                        $idStl = (int)$cuentaStl['id'];
                        $grupos = $desgloseStl[$idStl] ?? [];
                        $antenasStl = 0;
                        foreach ($grupos as $g) $antenasStl += (int)$g['antenas'];
                    ?>
                        <tr>
                            <td>
                                <b><?= h($cuentaStl['periodo'] ?: '—') ?></b>
                                <span class="muted" style="display:block;font-size:11px"><?= h($cuentaStl['recibo_numero'] ?: 'Sin N° de recibo') ?></span>
                            </td>
                            <td><?= h($cuentaStl['factura_numero'] ?: '—') ?></td>
                            <td><?= h(fechaCompra($cuentaStl['factura_fecha'] ?? '')) ?></td>
                            <td><?= (int)$antenasStl ?> en <?= count($grupos) ?> ubicación(es)</td>
                            <td><b><?= h(moneyCompra($cuentaStl['total_lineas'])) ?></b></td>
                            <td><?= h(moneyCompra($cuentaStl['factura_monto'])) ?></td>
                            <td>
                                <?php if ((int)$cuentaStl['cuadra'] === 1): ?>
                                    <span class="badge recibida"><i class="fas fa-check"></i> Cuadra</span>
                                <?php else: ?>
                                    <span class="badge stl-mal" title="Diferencia: <?= h(moneyCompra(abs((float)$cuentaStl['total_lineas'] - (float)$cuentaStl['factura_monto']))) ?>">
                                        <i class="fas fa-triangle-exclamation"></i> No cuadra
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (trim((string)($cuentaStl['archivo_desglose'] ?? '')) !== ''): ?>
                                    <a class="file-pill" href="descargar_compra.php?id=<?= $idStl ?>&amp;tipo=starlink_desglose" target="_blank" rel="noopener"><i class="fas fa-file-lines"></i> Desglose</a>
                                <?php endif; ?>
                                <?php if (trim((string)($cuentaStl['archivo_factura'] ?? '')) !== ''): ?>
                                    <a class="file-pill" href="descargar_compra.php?id=<?= $idStl ?>&amp;tipo=starlink_factura" target="_blank" rel="noopener"><i class="fas fa-file-invoice-dollar"></i> Factura</a>
                                <?php endif; ?>
                            </td>
                            <?php if ($puedeEditar): ?>
                                <td class="actions-cell">
                                    <a class="btn dark sm" href="exportar_starlink.php?cuenta=<?= $idStl ?>" target="_blank" rel="noopener" title="Descargar el desglose en Excel"><i class="fas fa-file-excel"></i> Excel</a>
                                    <button type="button" class="btn blue sm" onclick="verDesgloseStarlink(<?= $idStl ?>)" title="Ver el desglose del recibo"><i class="fas fa-list"></i> Desglose</button>
                                    <form method="POST" style="display:inline" onsubmit="return confirm('¿Enviar este desglose a la papelera? Se puede recuperar 30 días.');">
                                        <input type="hidden" name="accion" value="starlink_eliminar">
                                        <input type="hidden" name="id" value="<?= $idStl ?>">
                                        <button type="submit" class="btn red icon-btn" title="Eliminar"><i class="fas fa-trash"></i></button>
                                    </form>
                                </td>
                            <?php endif; ?>
                        </tr>
                        <tr class="stl-detalle" id="stlDetalle<?= $idStl ?>" style="display:none">
                            <td colspan="<?= $puedeEditar ? 9 : 8 ?>">
                                <table class="stl-tabla">
                                    <thead><tr><th>Ubicación (según el recibo)</th><th>N° Antenas</th><th>N° Factura</th><th>Fecha FC</th><th>Valor + IVA</th></tr></thead>
                                    <tbody>
                                        <?php $totStl = 0; foreach ($grupos as $g): $totStl += (float)$g['importe']; ?>
                                            <tr>
                                                <td><?= h($g['sucursal']) ?></td>
                                                <td><?= (int)$g['antenas'] ?></td>
                                                <td><?= h($cuentaStl['factura_numero'] ?: '—') ?></td>
                                                <td><?= h(fechaCompra($cuentaStl['factura_fecha'] ?? '')) ?></td>
                                                <td><?= h(moneyCompra($g['importe'])) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        <tr class="stl-total">
                                            <td>Totales</td>
                                            <td><?= (int)$antenasStl ?></td>
                                            <td></td><td></td>
                                            <td><?= h(moneyCompra($totStl)) ?></td>
                                        </tr>
                                    </tbody>
                                </table>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
        </section>

        <?php /* ==========================================================
                 LICENCIAS MICROSOFT: qué sucursal usa cada licencia
                 ========================================================== */ ?>
        <section class="maestro panel-compras" data-panel="licencias" id="seccionLicencias">
            <div class="maestro-head">
                <div class="maestro-title">
                    <h2><i class="fas fa-id-badge"></i> Licencias Microsoft · desglose por sucursal</h2>
                    <span><?= count($periodosLicGuardados) ?> mes(es) importado(s)<?= $periodoLic !== '' ? ' · ' . h($periodoLic) : '' ?></span>
                </div>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                    <?php if ($mesesLic): ?>
                        <form method="GET" style="display:flex;align-items:center;gap:6px">
                            <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= h($q) ?>"><?php endif; ?>
                            <?php if ($estadoFiltro !== ''): ?><input type="hidden" name="estado" value="<?= h($estadoFiltro) ?>"><?php endif; ?>
                            <select class="form-control" name="periodo_lic" style="height:38px;width:150px" onchange="this.form.submit()" title="Filtrar por período">
                                <option value="">Todos los meses</option>
                                <?php foreach ($mesesLic as $mes): ?>
                                    <option value="<?= h($mes) ?>" <?= $periodoLic === $mes ? 'selected' : '' ?>><?= h($mes) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                    <?php endif; ?>
                    <?php if ($puedeEditar): ?>
                        <button type="button" class="btn yellow admin-only" onclick="abrirModalLicencias()"><i class="fas fa-plus"></i> Nuevo mes de licencias</button>
                    <?php endif; ?>
                </div>
            </div>

            <div class="table-wrap">
                <?php if (!$periodosLicGuardados): ?>
                    <div class="empty">
                        Sin meses importados. Sube los dos CSV del tenant —el de usuarios y el de productos— y
                        escribe los montos de cada factura: el sistema reparte el gasto por sucursal.
                    </div>
                <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>Período</th>
                            <th>Licencias</th>
                            <th>Sucursales</th>
                            <th>Repartido</th>
                            <th>Facturado</th>
                            <th>Cuadra</th>
                            <th>Documentos</th>
                            <?php if ($puedeEditar): ?><th class="actions-col"></th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($periodosLicGuardados as $pLic):
                        $idLic = (int)$pLic['id'];
                        $rep = $desgloseLic[$idLic] ?? ['detalle' => [], 'por_proveedor' => [], 'descalces' => []];
                        $sucs = [];
                        $licencias = 0;
                        foreach ($rep['detalle'] as $d) { $sucs[$d['sucursal']] = true; $licencias += (int)$d['cantidad']; }
                    ?>
                        <tr>
                            <td>
                                <b><?= h($pLic['periodo'] ?: '—') ?></b>
                                <?php if ($rep['descalces']): ?>
                                    <span class="muted" style="display:block;font-size:11px;color:#b45309">
                                        <?= count($rep['descalces']) ?> descalce(s) entre lo facturado y lo asignado
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td><?= (int)$licencias ?></td>
                            <td><?= count($sucs) ?></td>
                            <td><b><?= h(moneyCompra($pLic['total_asignado'])) ?></b></td>
                            <td><?= h(moneyCompra($pLic['total_facturado'])) ?></td>
                            <td>
                                <?php if ((int)$pLic['cuadra'] === 1): ?>
                                    <span class="badge recibida"><i class="fas fa-check"></i> Cuadra</span>
                                <?php else: ?>
                                    <span class="badge stl-mal" title="Diferencia: <?= h(moneyCompra(abs((float)$pLic['total_asignado'] - (float)$pLic['total_facturado']))) ?>">
                                        <i class="fas fa-triangle-exclamation"></i> No cuadra
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (trim((string)($pLic['archivo_csv'] ?? '')) !== ''): ?>
                                    <a class="file-pill" href="descargar_compra.php?id=<?= $idLic ?>&amp;tipo=licencias_usuarios" target="_blank" rel="noopener"><i class="fas fa-users"></i> Usuarios</a>
                                <?php endif; ?>
                                <?php if (trim((string)($pLic['archivo_productos'] ?? '')) !== ''): ?>
                                    <a class="file-pill" href="descargar_compra.php?id=<?= $idLic ?>&amp;tipo=licencias_productos" target="_blank" rel="noopener"><i class="fas fa-box"></i> Productos</a>
                                <?php endif; ?>
                            </td>
                            <?php if ($puedeEditar): ?>
                                <td class="actions-cell">
                                    <a class="btn dark sm" href="exportar_licencias_ms.php?periodo_id=<?= $idLic ?>" target="_blank" rel="noopener" title="Descargar el desglose en Excel"><i class="fas fa-file-excel"></i> Excel</a>
                                    <?php /* Para cuando la factura del segundo proveedor llega dias despues: se le
                                             suma a este mes sin borrarlo ni volver a subir el CSV. */ ?>
                                    <button type="button" class="btn yellow sm" onclick="abrirAgregarFacturaLic(<?= $idLic ?>, '<?= h($pLic['periodo']) ?>')" title="Sumarle la factura de otro proveedor a este mes"><i class="fas fa-file-invoice-dollar"></i> Agregar factura</button>
                                    <?php /* Y lo mismo para el CSV de productos: sin el no se sabe cuantas
                                             licencias compro cada proveedor y el reparto queda mal, asi que
                                             cuando falta el boton lo dice en rojo. */ ?>
                                    <?php /* Lo que importa no es que el archivo este subido, sino que se haya
         podido leer: el de agosto llego sin encabezados y quedo en cero. */ ?>
                                    <?php $faltanProdLic = (int)($pLic['n_suscripciones'] ?? 0) === 0; ?>
                                    <button type="button" class="btn <?= $faltanProdLic ? 'red' : 'dark' ?> sm" onclick="abrirAgregarProductosLic(<?= $idLic ?>, '<?= h($pLic['periodo']) ?>', <?= $faltanProdLic ? 'false' : 'true' ?>)" title="El CSV de productos del tenant: dice de que proveedor es cada licencia"><i class="fas fa-box"></i> <?= $faltanProdLic ? 'Falta productos' : 'Cambiar productos' ?></button>
                                    <button type="button" class="btn blue sm" onclick="verDesgloseLicencias(<?= $idLic ?>)" title="Ver el desglose por sucursal"><i class="fas fa-list"></i> Desglose</button>
                                    <?php /* La planilla de RRHH no llega a todos: los que quedan fuera salen
                                             en el Excel como "Sin centro de costo". Aca se les escribe. */ ?>
                                    <button type="button" class="btn dark sm" onclick="abrirCentrosLic(<?= $idLic ?>, '<?= h($pLic['periodo']) ?>')" title="Ver y completar el centro de costo de cada persona"><i class="fas fa-sitemap"></i> Centros de costo</button>
                                    <form method="POST" style="display:inline" onsubmit="return confirm('¿Enviar este mes a la papelera? Se puede recuperar 30 días.');">
                                        <input type="hidden" name="accion" value="licms_eliminar">
                                        <input type="hidden" name="id" value="<?= $idLic ?>">
                                        <button type="submit" class="btn red icon-btn" title="Eliminar"><i class="fas fa-trash"></i></button>
                                    </form>
                                </td>
                            <?php endif; ?>
                        </tr>
                        <tr class="stl-detalle" id="licDetalle<?= $idLic ?>" style="display:none">
                            <td colspan="<?= $puedeEditar ? 8 : 7 ?>">
                                <?php if ($rep['descalces']): ?>
                                    <div style="margin-bottom:10px;padding:9px 12px;border-radius:8px;background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;font-size:11px;font-weight:900">
                                        <i class="fas fa-triangle-exclamation"></i>
                                        <?php foreach ($rep['descalces'] as $dx): ?>
                                            <span style="margin-right:14px"><?= h($dx['tipo']) ?>: <?= (int)$dx['facturadas'] ?> facturadas / <?= (int)$dx['asignadas'] ?> en uso</span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                                <table class="stl-tabla">
                                    <thead><tr><th>Sucursal</th><th>Tipo de licencia</th><th>Proveedor</th><th>N° Factura</th><th>Cantidad</th><th>Valor c/u</th><th>Valor total</th></tr></thead>
                                    <tbody>
                                        <?php $totLic = 0; $cantLic = 0; foreach ($rep['detalle'] as $d): $totLic += (float)$d['valor_total']; $cantLic += (int)$d['cantidad']; ?>
                                            <tr>
                                                <td><?= h($d['sucursal']) ?></td>
                                                <td><?= h($d['tipo']) ?></td>
                                                <td><?= h($d['proveedor'] ?: '—') ?><?= !empty($d['proveedor_repartido']) ? ' <span title="Este tipo lo venden los dos proveedores: el reparto es proporcional a lo comprado, no un dato del tenant." style="color:#b45309">(*)</span>' : '' ?></td>
                                                <td><?= h($d['factura_numero'] ?? '') ?></td>
                                                <td><?= $d['cantidad'] > 0 ? (int)$d['cantidad'] : '—' ?></td>
                                                <td><?= $d['valor_unitario'] > 0 ? h(unitarioLicencia($d['valor_unitario'])) : '—' ?></td>
                                                <td><?= h(moneyCompra($d['valor_total'])) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        <tr class="stl-total">
                                            <td>Totales</td><td></td><td></td><td></td>
                                            <td><?= (int)$cantLic ?></td><td></td>
                                            <td><?= h(moneyCompra($totLic)) ?></td>
                                        </tr>
                                    </tbody>
                                </table>
                                <?php if (!empty($rep['mixtos'])): ?>
                                    <p style="margin:8px 0 0;font-size:11px;color:#78716c;font-weight:700;line-height:1.5">
                                        <b>(*)</b> Estas licencias las venden los dos proveedores y Microsoft las junta en una sola bolsa
                                        por producto: no registra de qué compra salió la de cada usuario. Por eso se suma lo que
                                        cobran ambos y se divide por las licencias en uso, de modo que todas cuestan lo mismo.
                                        La suma sigue calzando exacto con las dos facturas.<br>
                                        <?php foreach ($rep['mixtos'] as $mx):
                                            $partes = [];
                                            foreach ($mx['proveedores'] as $prov => $uds) $partes[] = h($prov) . ' ' . (int)$uds;
                                        ?>
                                            <span style="display:inline-block;margin-right:16px<?= !empty($mx['sin_factura']) ? ';color:#b91c1c' : '' ?>"><?= h($mx['tipo']) ?>: <?= implode(' · ', $partes) ?> de <?= (int)$mx['total'] ?> en total<?= !empty($mx['sin_factura']) ? ' — falta la factura de ' . h(implode(' y ', $mx['sin_factura'])) . ', el valor c/u está incompleto' : '' ?></span>
                                        <?php endforeach; ?>
                                    </p>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
        </section>
        <?php /* ==========================================================
                 SECCIONES CREADAS DESDE LA PÁGINA
                 Una por cada una que exista: no hay nada escrito a mano.
                 ========================================================== */ ?>
        <?php foreach ($seccionesCreadas as $sec):
            $secClave = (string)$sec['clave'];
            $secResumen = $sec['resumen'];
        ?>
            <section class="maestro panel-compras" data-panel="sec_<?= h($secClave) ?>">
                <div class="maestro-head">
                    <div class="maestro-title">
                        <h2><i class="fas <?= h($sec['icono']) ?>"></i> <?= h($sec['titulo']) ?></h2>
                        <span><?= count($sec['facturas']) ?> factura(s)<?= $sec['periodo_filtro'] !== '' ? ' · ' . h($sec['periodo_filtro']) : '' ?><?= $secResumen['total'] > 0 ? ' · ' . h(moneyCompra($secResumen['total'])) . ' repartidos' : '' ?></span>
                    </div>
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                        <?php if ($sec['periodos']): ?>
                            <form method="GET" style="display:flex;align-items:center;gap:6px">
                                <input type="hidden" name="panel" value="sec_<?= h($secClave) ?>">
                                <select class="form-control" name="periodo_<?= h($secClave) ?>" style="height:38px;width:150px" onchange="this.form.submit()" title="Filtrar por mes">
                                    <option value="">Todos los meses</option>
                                    <?php foreach ($sec['periodos'] as $per): ?>
                                        <option value="<?= h($per) ?>" <?= $sec['periodo_filtro'] === $per ? 'selected' : '' ?>><?= h($per) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </form>
                        <?php endif; ?>
                        <?php if ($puedeEditar): ?>
                            <a class="btn dark sm" href="exportar_seccion.php?seccion=<?= (int)$sec['id'] ?><?= $sec['periodo_filtro'] !== '' ? '&periodo=' . h(urlencode($sec['periodo_filtro'])) : '' ?>" target="_blank" rel="noopener"><i class="fas fa-file-excel"></i> Excel</a>
                            <button type="button" class="btn yellow admin-only" onclick="abrirModalFacturaSeccion(<?= (int)$sec['id'] ?>, '<?= h(addslashes($sec['titulo'])) ?>')"><i class="fas fa-plus"></i> Nueva factura</button>
                            <form method="POST" style="display:inline" onsubmit="return confirm('¿Enviar la sección «<?= h(addslashes($sec['titulo'])) ?>» y sus facturas a la papelera? Se puede recuperar 30 días.');">
                                <input type="hidden" name="accion" value="seccion_eliminar">
                                <input type="hidden" name="id" value="<?= (int)$sec['id'] ?>">
                                <button type="submit" class="btn red icon-btn admin-only" title="Eliminar la sección"><i class="fas fa-trash"></i></button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="table-wrap">
                    <?php if (!$sec['facturas']): ?>
                        <div class="empty">
                            Sin facturas todavía. Pulsa <b>Nueva factura</b>, sube el documento y escribe cuánto
                            va a cada sucursal: el sistema comprueba que la suma dé el total.
                        </div>
                    <?php else: ?>
                    <table>
                        <thead>
                            <tr>
                                <th>Mes</th>
                                <th>Proveedor</th>
                                <th>N° Factura</th>
                                <th>Fecha</th>
                                <th>Total factura</th>
                                <th>Repartido</th>
                                <th>Cuadra</th>
                                <th>Documento</th>
                                <?php if ($puedeEditar): ?><th class="actions-col"></th><?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($sec['facturas'] as $fac): $idFac = (int)$fac['id']; ?>
                            <tr>
                                <td><b><?= h($fac['periodo'] ?: '—') ?></b></td>
                                <td><?= h($fac['proveedor'] ?: '—') ?></td>
                                <td><?= h($fac['factura_numero'] ?: '—') ?></td>
                                <td><?= h(fechaCompra($fac['factura_fecha'] ?? '')) ?></td>
                                <td><b><?= h(moneyCompra($fac['monto_total'])) ?></b></td>
                                <td><?= h(moneyCompra($fac['repartido'])) ?> <span class="muted" style="font-size:11px">en <?= count($fac['detalle']) ?></span></td>
                                <td>
                                    <?php if ((int)$fac['cuadra'] === 1): ?>
                                        <span class="badge recibida"><i class="fas fa-check"></i> Cuadra</span>
                                    <?php else: ?>
                                        <span class="badge stl-mal" title="Diferencia: <?= h(moneyCompra(abs((float)$fac['monto_total'] - (float)$fac['repartido']))) ?>"><i class="fas fa-triangle-exclamation"></i> No cuadra</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (trim((string)($fac['archivo'] ?? '')) !== ''): ?>
                                        <a class="file-pill" href="descargar_compra.php?id=<?= $idFac ?>&amp;tipo=reparto" target="_blank" rel="noopener"><i class="fas fa-file-invoice"></i> Factura</a>
                                    <?php else: ?>
                                        <span class="file-pill falta"><i class="fas fa-file-circle-xmark"></i> Sin documento</span>
                                    <?php endif; ?>
                                </td>
                                <?php if ($puedeEditar): ?>
                                    <td class="actions-cell">
                                        <button type="button" class="btn blue sm" onclick="verDetalleSeccion(<?= $idFac ?>)" title="Ver el reparto"><i class="fas fa-list"></i> Reparto</button>
                                        <form method="POST" style="display:inline" onsubmit="return confirm('¿Enviar esta factura a la papelera? Se puede recuperar 30 días.');">
                                            <input type="hidden" name="accion" value="seccion_factura_eliminar">
                                            <input type="hidden" name="id" value="<?= $idFac ?>">
                                            <button type="submit" class="btn red icon-btn" title="Eliminar"><i class="fas fa-trash"></i></button>
                                        </form>
                                    </td>
                                <?php endif; ?>
                            </tr>
                            <tr class="stl-detalle" id="secDetalle<?= $idFac ?>" style="display:none">
                                <td colspan="<?= $puedeEditar ? 9 : 8 ?>">
                                    <?php if (trim((string)($fac['observacion'] ?? '')) !== ''): ?>
                                        <p style="margin:0 0 8px;font-size:12px;color:#57534e;font-weight:800"><?= h($fac['observacion']) ?></p>
                                    <?php endif; ?>
                                    <table class="stl-tabla">
                                        <thead><tr><th>Sucursal</th><th style="width:160px">Monto</th></tr></thead>
                                        <tbody>
                                            <?php foreach ($fac['detalle'] as $d): ?>
                                                <tr><td><?= h($d['sucursal']) ?></td><td><?= h(moneyCompra($d['monto'])) ?></td></tr>
                                            <?php endforeach; ?>
                                            <tr class="stl-total">
                                                <td>Total repartido</td>
                                                <td><?= h(moneyCompra($fac['repartido'])) ?></td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>

                    <?php if ($secResumen['por_sucursal']): ?>
                        <div style="padding:16px 18px;border-top:1px solid var(--line)">
                            <label style="margin-bottom:8px">Total por sucursal<?= $sec['periodo_filtro'] !== '' ? ' · ' . h($sec['periodo_filtro']) : ' · todos los meses' ?></label>
                            <table class="stl-tabla">
                                <thead><tr><th>Sucursal</th><th style="width:170px">Monto</th></tr></thead>
                                <tbody>
                                    <?php foreach ($secResumen['por_sucursal'] as $sucursal => $monto): ?>
                                        <tr><td><?= h($sucursal) ?></td><td><?= h(moneyCompra($monto)) ?></td></tr>
                                    <?php endforeach; ?>
                                    <tr class="stl-total"><td>Total</td><td><?= h(moneyCompra($secResumen['total'])) ?></td></tr>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
            </section>
        <?php endforeach; ?>
    </section>
</main>

<script>
/* Pestañas. No hay ninguna sección escrita acá adentro: se guía por los
   data-panel del HTML, así que agregar una sección nueva no obliga a tocar
   este código. */
function mostrarPanelCompras(nombre){
    document.querySelectorAll('.panel-compras').forEach(function(s){
        s.classList.toggle('abierto', s.getAttribute('data-panel') === nombre);
    });
    let ayuda = '';
    document.querySelectorAll('.pestana').forEach(function(b){
        const suya = b.getAttribute('data-panel') === nombre;
        b.classList.toggle('activa', suya);
        if(suya) ayuda = b.getAttribute('data-ayuda') || '';
    });
    const linea = document.getElementById('pestanaAyuda');
    if(linea) linea.textContent = ayuda;
    try { localStorage.setItem('comprasPanel', nombre); } catch(e){}
}

(function(){
    const nav = document.getElementById('pestanasCompras');
    if(!nav) return;
    const paneles = [...document.querySelectorAll('.panel-compras')].map(function(s){ return s.getAttribute('data-panel'); });
    if(!paneles.length) return;

    /* El servidor dice cuál abrir cuando se acaba de guardar algo o hay un
       filtro puesto; si eligió la primera, entonces manda lo recordado. */
    let inicial = nav.getAttribute('data-inicial') || paneles[0];
    if(inicial === paneles[0]){
        let guardado = null;
        try { guardado = localStorage.getItem('comprasPanel'); } catch(e){}
        if(guardado && paneles.indexOf(guardado) >= 0) inicial = guardado;
    }
    if(paneles.indexOf(inicial) < 0) inicial = paneles[0];
    mostrarPanelCompras(inicial);
})();
</script>

<?php if ($puedeEditar): ?>
<!-- Modal: crear / editar compra -->
<div class="modal-backdrop" id="modalCompra" aria-hidden="true">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="modalTituloCompra">
        <div class="modal-head">
            <h3 id="modalTituloCompra"><i class="fas fa-cart-shopping"></i> Nueva compra</h3>
            <button type="button" class="btn gray" onclick="cerrarModalCompra()"><i class="fas fa-xmark"></i> Cerrar</button>
        </div>
        <div class="modal-body">
            <form method="POST" id="formCompra" autocomplete="off" enctype="multipart/form-data">
                <input type="hidden" name="id" id="id">
                <input type="hidden" name="volver_q" value="<?= h($q) ?>">
                <input type="hidden" name="volver_estado" value="<?= h($estadoFiltro) ?>">

                <!-- Paso 1: la cotización va primero. Hasta subirla, el resto queda bloqueado. -->
                <div class="paso-uno">
                    <label><span class="paso-num">1</span> Cotización del proveedor (PDF o imagen)</label>
                    <input class="form-control" type="file" name="archivo_cotizacion" id="archivo_cotizacion" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required>
                    <p class="hint" id="hintCotizacion">Súbela primero: si es un PDF se leen solos el proveedor, el monto y la fecha.</p>
                </div>

                <p class="paso-aviso" id="avisoBloqueo"><i class="fas fa-lock"></i> Sube la cotización para completar el resto de los datos.</p>

                <fieldset class="campos-bloqueables" id="camposCompra" disabled>
                    <div class="form-grid">
                        <div class="full">
                            <label><span class="paso-num">2</span> Artículos <span class="muted" style="text-transform:none;font-weight:700">— uno por fila, con su precio y a quién va</span></label>
                            <div class="items-wrap">
                                <table class="items-tabla">
                                    <thead>
                                        <tr>
                                            <th style="width:56px">Cant.</th>
                                            <th>Descripción artículo</th>
                                            <th style="width:120px">Precio</th>
                                            <th style="width:150px">Sucursal</th>
                                            <th style="width:150px">Motivo</th>
                                            <th style="width:150px">Usuario final</th>
                                            <th style="width:34px"></th>
                                        </tr>
                                    </thead>
                                    <tbody id="itemsBody"></tbody>
                                </table>
                            </div>
                            <div class="items-pie">
                                <button type="button" class="maestro-add-item" onclick="agregarItemCompra()"><i class="fas fa-plus"></i> Agregar artículo</button>
                                <div class="items-totales">
                                    <div><span>Valor neto</span><b id="montoCalculado">$0</b></div>
                                    <div><span>IVA 19%</span><b id="ivaCalculado">$0</b></div>
                                    <div class="con-iva"><span>Total con IVA</span><b id="totalConIva">$0</b></div>
                                </div>
                            </div>
                        </div>
                        <div>
                            <label>Proveedor</label>
                            <input class="form-control" type="text" name="proveedor" id="proveedor" placeholder="Ej: Dimacofi">
                        </div>
                        <div>
                            <label>Solicitante</label>
                            <select class="form-control" name="solicitante_opcion" id="solicitante_opcion" onchange="alternarSolicitanteOtro()">
                                <option value="">— Seleccionar —</option>
                                <?php foreach ($SOLICITANTES_COMPRA as $sol): ?>
                                    <option value="<?= h($sol) ?>"><?= h($sol) ?></option>
                                <?php endforeach; ?>
                                <option value="Otro">Otro…</option>
                            </select>
                            <input class="form-control" type="text" name="solicitante_otro" id="solicitante_otro" placeholder="Escribe quién pidió la compra" style="display:none;margin-top:8px">
                        </div>
                        <div>
                            <label>Fecha de la cotización</label>
                            <input class="form-control" type="date" name="fecha_cotizacion" id="fecha_cotizacion">
                        </div>
                        <div class="full">
                            <label>Observaciones</label>
                            <textarea class="form-control" name="observaciones" id="observaciones" placeholder="Notas internas opcionales"></textarea>
                        </div>
                    </div>
                </fieldset>

                <div class="form-actions">
                    <button type="submit" class="btn red delete-btn" id="btnEliminarCompra" name="accion" value="eliminar" formnovalidate style="display:none" onclick="return confirm('Seguro que quieres eliminar esta compra y sus documentos?');"><i class="fas fa-trash"></i> Eliminar</button>
                    <button type="button" class="btn gray" onclick="limpiarFormularioCompra()"><i class="fas fa-rotate-left"></i> Limpiar</button>
                    <button type="submit" class="btn yellow" id="btnGuardarCompra" name="accion" value="guardar" disabled><i class="fas fa-save"></i> Guardar</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal: asignar orden de compra -->
<div class="modal-backdrop" id="modalOc" aria-hidden="true">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="modalTituloOc" style="width:min(560px,100%)">
        <div class="modal-head">
            <h3 id="modalTituloOc"><i class="fas fa-file-signature"></i> Asignar orden de compra</h3>
            <button type="button" class="btn gray" onclick="cerrarModalOc()"><i class="fas fa-xmark"></i> Cerrar</button>
        </div>
        <div class="modal-body">
            <form method="POST" id="formOc" autocomplete="off" enctype="multipart/form-data">
                <input type="hidden" name="accion" value="asignar_oc">
                <input type="hidden" name="id" id="oc_id">
                <input type="hidden" name="volver_q" value="<?= h($q) ?>">
                <input type="hidden" name="volver_estado" value="<?= h($estadoFiltro) ?>">

                <p class="hint" id="ocDetalle" style="margin:0 0 14px;font-size:13px;color:#111"></p>

                <!-- Paso 1: primero el documento de la OC. -->
                <div class="paso-uno" id="pasoUnoOc">
                    <label><span class="paso-num">1</span> Autorización / documento de la OC (PDF o imagen)</label>
                    <input class="form-control" type="file" name="archivo_oc" id="archivo_oc" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required>
                    <p class="hint" id="hintOc">Súbelo primero: se completa sola la fecha del documento.</p>
                </div>

                <p class="paso-aviso" id="avisoBloqueoOc"><i class="fas fa-lock"></i> Sube el documento para completar el número y la fecha.</p>

                <fieldset class="campos-bloqueables" id="camposOc" disabled>
                    <div class="form-grid">
                        <div>
                            <label><span class="paso-num">2</span> Número de OC</label>
                            <input class="form-control" type="text" name="numero_oc" id="numero_oc" placeholder="Ej: 122298" required oninput="validarNumeroOc()">
                            <p class="hint" id="hintNumeroOc">Obligatorio para poder guardar.</p>
                        </div>
                        <div>
                            <label>Fecha de la OC</label>
                            <input class="form-control" type="date" name="fecha_oc" id="fecha_oc" onchange="validarNumeroOc()">
                        </div>
                    </div>
                </fieldset>

                <div class="form-actions">
                    <button type="button" class="btn gray" onclick="cerrarModalOc()">Cancelar</button>
                    <button type="submit" class="btn yellow" id="btnGuardarOc" disabled><i class="fas fa-save"></i> Guardar OC</button>
                </div>
            </form>

            <form method="POST" id="formEstado" style="margin-top:14px;border-top:1px solid var(--line);padding-top:14px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
                <input type="hidden" name="accion" value="cambiar_estado">
                <input type="hidden" name="id" id="estado_id">
                <input type="hidden" name="volver_q" value="<?= h($q) ?>">
                <input type="hidden" name="volver_estado" value="<?= h($estadoFiltro) ?>">
                <span style="font-size:10px;font-weight:900;text-transform:uppercase;color:#555">Marcar como:</span>
                <button type="submit" class="btn sm gray" name="estado" value="recibida"><i class="fas fa-box-open"></i> Recibida</button>
                <button type="submit" class="btn sm gray" name="estado" value="anulada" onclick="return confirm('Marcar esta compra como anulada?');"><i class="fas fa-ban"></i> Anulada</button>
                <button type="submit" class="btn sm gray" name="estado" value="pendiente_oc"><i class="fas fa-rotate-left"></i> Volver a pendiente</button>
            </form>
        </div>
    </div>
</div>

<!-- Modal: importar el desglose Starlink del mes -->
<div class="modal-backdrop" id="modalStarlink" aria-hidden="true">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="modalTituloStl">
        <div class="modal-head">
            <h3 id="modalTituloStl"><i class="fas fa-satellite-dish"></i> Nueva cuenta Starlink</h3>
            <button type="button" class="btn gray" onclick="cerrarModalStarlink()"><i class="fas fa-xmark"></i> Cerrar</button>
        </div>
        <div class="modal-body">
            <form method="POST" id="formStarlink" autocomplete="off" enctype="multipart/form-data">
                <input type="hidden" name="accion" value="starlink_guardar">
                <input type="hidden" name="stl_lineas" id="stl_lineas">
                <input type="hidden" name="stl_hash" id="stl_hash">
                <input type="hidden" name="stl_recibo" id="stl_recibo">
                <input type="hidden" name="stl_cuenta" id="stl_cuenta">
                <input type="hidden" name="stl_fecha_recibo" id="stl_fecha_recibo">
                <input type="hidden" name="stl_total_pdf" id="stl_total_pdf">

                <!-- Paso 1: el recibo de la cuenta Starlink, el que trae el detalle por antena. -->
                <div class="paso-uno" id="stlPasoUno">
                    <label><span class="paso-num">1</span> PDF con el detalle por antena</label>
                    <input class="form-control" type="file" name="stl_archivo_desglose" id="stl_archivo_desglose" accept=".pdf,application/pdf" required>
                    <p class="hint" id="stlHintDesglose">Es el PDF que se baja de la cuenta Starlink. De ahí sale el gasto de cada sucursal.</p>
                </div>

                <p class="paso-aviso" id="stlAvisoBloqueo"><i class="fas fa-lock"></i> Sube el recibo del desglose para continuar.</p>

                <fieldset class="campos-bloqueables" id="stlCampos" disabled>
                    <!-- Antenas que el recibo no nombró. -->
                    <div class="stl-pendientes oculto" id="stlPendientes">
                        <h4><i class="fas fa-triangle-exclamation"></i> Antenas sin nombre en el recibo</h4>
                        <p class="hint">Escribe a qué corresponde cada una, como lo escribirías en la planilla. Queda recordado para los próximos meses.</p>
                        <div id="stlPendientesLista"></div>
                    </div>

                    <div style="margin-top:14px">
                        <label><span class="paso-num">2</span> Desglose <span class="muted" style="text-transform:none;font-weight:700">— agrupado con los nombres que trae el recibo</span></label>
                        <div class="items-wrap" style="margin-top:6px">
                            <table class="stl-tabla" id="stlTablaDesglose">
                                <thead>
                                    <tr>
                                        <th>Ubicación (según el recibo)</th>
                                        <th style="width:110px">N° Antenas</th>
                                        <th style="width:140px">Valor + IVA</th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>

                    <div class="form-grid" style="margin-top:16px">
                        <div class="full">
                            <label><span class="paso-num">3</span> Factura del proveedor (PDF) <span class="muted" style="text-transform:none;font-weight:700">— opcional, para comprobar que cuadre</span></label>
                            <input class="form-control" type="file" name="stl_archivo_factura" id="stl_archivo_factura" accept=".pdf,application/pdf">
                            <p class="hint" id="stlHintFactura">Si la subes se leen solos el número, la fecha y el monto. También puedes escribirlos a mano.</p>
                        </div>
                        <div>
                            <label>N° de factura</label>
                            <input class="form-control" type="text" name="stl_factura_numero" id="stl_factura_numero" placeholder="Ej: 3141823">
                        </div>
                        <div>
                            <label>Fecha de la factura</label>
                            <input class="form-control" type="date" name="stl_factura_fecha" id="stl_factura_fecha">
                        </div>
                        <div>
                            <label>Monto facturado</label>
                            <input class="form-control" type="text" name="stl_factura_monto" id="stl_factura_monto" placeholder="Ej: $1.214.008" inputmode="numeric" oninput="formatearMontoStarlink(this)">
                        </div>
                    </div>

                    <!-- Paso 4: la conciliación. -->
                    <div class="stl-conc" id="stlConciliacion">
                        <div id="stlConcTexto"><i class="fas fa-circle-info"></i> Sube el recibo para ver el total.</div>
                        <div class="stl-cifras">
                            <div><span>Total desglose</span><b id="stlTotalDesglose">$0</b></div>
                            <div><span>Facturado</span><b id="stlTotalFactura">—</b></div>
                            <div><span>Diferencia</span><b id="stlDiferencia">—</b></div>
                        </div>
                    </div>
                </fieldset>

                <div class="form-actions">
                    <button type="button" class="btn gray" onclick="limpiarFormularioStarlink()"><i class="fas fa-rotate-left"></i> Limpiar</button>
                    <button type="submit" class="btn yellow" id="stlBtnGuardar" disabled><i class="fas fa-save"></i> Guardar desglose</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal: importar el mes de licencias Microsoft -->
<div class="modal-backdrop" id="modalLicencias" aria-hidden="true">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="modalTituloLic">
        <div class="modal-head">
            <h3 id="modalTituloLic"><i class="fas fa-id-badge"></i> Nuevo mes de licencias Microsoft</h3>
            <button type="button" class="btn gray" onclick="cerrarModalLicencias()"><i class="fas fa-xmark"></i> Cerrar</button>
        </div>
        <div class="modal-body">
            <form method="POST" id="formLicencias" autocomplete="off" enctype="multipart/form-data">
                <input type="hidden" name="accion" value="licms_guardar">
                <input type="hidden" name="licms_lineas" id="licms_lineas">
                <input type="hidden" name="licms_suscripciones" id="licms_suscripciones">
                <input type="hidden" name="licms_facturas" id="licms_facturas">
                <input type="hidden" name="licms_hash" id="licms_hash">
                <input type="hidden" name="licms_centros" id="licms_centros" value="[]">

                <?php /* =========================================================
                         TODOS LOS ARCHIVOS DEL MES, DE UNA VEZ

                         Los pasos numerados de abajo siguen ahi y siguen sirviendo.
                         Esto es el camino corto: se sueltan los archivos juntos y el
                         sistema los reparte solo.
                         ========================================================= */ ?>
                <div class="lic-soltar" id="licSoltar">
                    <div class="lic-soltar-cara">
                        <i class="fas fa-cloud-arrow-up"></i>
                        <div>
                            <b>Suelta aquí todos los archivos del mes</b>
                            <span>El CSV de usuarios, el de productos, las facturas de los dos proveedores y la planilla de centros de costo. En cualquier orden: el sistema reconoce cuál es cuál mirando lo que trae dentro.</span>
                        </div>
                        <button type="button" class="btn yellow" onclick="document.getElementById('licSoltarInput').click()">
                            <i class="fas fa-folder-open"></i> Elegir los archivos
                        </button>
                    </div>
                    <input type="file" id="licSoltarInput" multiple accept=".csv,.txt,.xlsx,.xlsm,.pdf" style="display:none">
                </div>

                <div class="items-wrap oculto" id="licSoltarCaja" style="margin:10px 0 4px">
                    <table class="stl-tabla" id="licSoltarTabla">
                        <thead><tr><th>Archivo</th><th style="width:170px">Qué es</th><th>Qué se leyó</th></tr></thead>
                        <tbody></tbody>
                    </table>
                </div>
                <p class="hint oculto" id="licSoltarAviso"></p>
                <!-- Paso 1: quién tiene qué licencia. -->
                <div class="paso-uno" id="licPasoUno">
                    <label><span class="paso-num">1</span> Usuarios del tenant <span class="muted" style="text-transform:none;font-weight:700">— CSV o Excel</span></label>
                    <input class="form-control" type="file" name="licms_archivo_usuarios" id="licms_archivo_usuarios" accept=".csv,.xlsx,.xlsm,text/csv" required>
                    <p class="hint" id="licHintUsuarios">Es el export de usuarios activos. De ahí sale quién tiene cada licencia; la sucursal se saca cruzando el correo contra el maestro de usuarios.</p>
                </div>

                <p class="paso-aviso" id="licAvisoBloqueo"><i class="fas fa-lock"></i> Sube el CSV de usuarios para continuar.</p>

                <fieldset class="campos-bloqueables" id="licCampos" disabled>
                    <!-- Lo que no se pudo resolver. -->
                    <div class="stl-pendientes oculto" id="licPendTipos">
                        <h4><i class="fas fa-triangle-exclamation"></i> Licencias que no están en el catálogo</h4>
                        <p class="hint">Dile a qué corresponde cada una, o márcala como no facturable si es gratis. Queda recordado.</p>
                        <div id="licPendTiposLista"></div>
                    </div>

                    <div class="stl-pendientes oculto" id="licPendSuc">
                        <h4><i class="fas fa-triangle-exclamation"></i> Usuarios sin sucursal</h4>
                        <p class="hint">No están en el maestro de usuarios o no tienen sucursal. Escribe a qué sucursal cargar su licencia: <b>queda recordado y el próximo mes ya no se pregunta</b>.</p>
                        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:8px">
                            <select class="form-control" id="licSucursalMasiva" style="width:190px"></select>
                            <button type="button" class="maestro-add-item" onclick="asignarTodasSucursalLic()"><i class="fas fa-wand-magic-sparkles"></i> Poner esta a todos los que faltan</button>
                        </div>
                        <div id="licPendSucLista"></div>
                    </div>

                    <!-- Paso 2: el CSV de productos, que dice quién vende qué. -->
                    <div style="margin-top:14px">
                        <label><span class="paso-num">2</span> CSV de productos del tenant <span class="muted" style="text-transform:none;font-weight:700">— es el que dice de qué proveedor es cada licencia</span></label>
                        <input class="form-control" type="file" name="licms_archivo_productos" id="licms_archivo_productos" accept=".csv,.xlsx,.xlsm,text/csv">
                        <p class="hint" id="licHintProductos">Súbelo también: sin él las filas quedan sin proveedor y no se pueden usar los precios de cada factura.</p>
                        <div class="items-wrap oculto" id="licCajaProductos" style="margin-top:8px">
                            <table class="stl-tabla" id="licTablaProductos">
                                <thead><tr><th>Tipo de licencia</th><th style="width:110px">En uso</th><th>Proveedores</th></tr></thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Paso 3: la matriz. -->
                    <div style="margin-top:16px">
                        <label><span class="paso-num">3</span> Licencias por sucursal <span class="muted" style="text-transform:none;font-weight:700">— contadas del CSV</span></label>
                        <div class="items-wrap" style="margin-top:6px;max-height:280px;overflow-y:auto">
                            <table class="stl-tabla" id="licTablaMatriz">
                                <thead><tr><th>Sucursal</th></tr></thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Paso 4: los montos de las facturas. -->
                    <div style="margin-top:16px">
                        <label><span class="paso-num">4</span> Montos de las facturas <span class="muted" style="text-transform:none;font-weight:700">— lo que cobra cada proveedor</span></label>
                        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:6px 0 4px">
                            <select class="form-control" id="licFacturaProveedor" style="width:170px"></select>
                            <input class="form-control" type="file" id="licArchivoFactura" accept=".pdf,.xlsx,.xlsm,.csv" style="flex:1;min-width:220px">
                        </div>
                        <p class="hint" id="licHintFacturas">Sube lo que te manda cada proveedor: el Excel de Claro o el PDF de la factura de Cloud SCP. Los montos se llenan solos; también puedes escribirlos a mano.</p>
                        <div class="items-wrap" style="margin-top:6px">
                            <table class="stl-tabla" id="licTablaFacturas">
                                <thead>
                                    <tr>
                                        <th>Proveedor</th><th>Tipo de licencia</th>
                                        <th style="width:120px">N° factura</th><th style="width:135px">Fecha</th>
                                        <th style="width:110px">Cant.</th><th style="width:140px">Valor total</th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-top:8px;flex-wrap:wrap">
                            <button type="button" class="maestro-add-item" onclick="agregarCargoLicencias()"><i class="fas fa-plus"></i> Agregar cargo suelto (consumo extra)</button>
                            <div style="display:flex;align-items:center;gap:8px">
                                <?php /* La factura llega con un mes de desfase: la de octubre paga
                                         septiembre. El mes que se guarda es el que se paga. */ ?>
                                <label style="margin:0;font-size:10px" title="La factura de octubre paga septiembre: elige el mes que se está pagando">Mes que se paga</label>
                                <input class="form-control" type="month" name="licms_periodo" id="licms_periodo" style="width:170px"
                                       oninput="this.dataset.tocado = '1'" title="La factura de octubre paga septiembre">
                            </div>
                        </div>
                    </div>

                    <!-- Paso 5: la conciliación. -->
                    <div class="stl-conc" id="licConciliacion">
                        <div id="licConcTexto"><i class="fas fa-circle-info"></i> Sube el CSV de usuarios para empezar.</div>
                        <div class="stl-cifras">
                            <div><span>Repartido</span><b id="licTotalRepartido">$0</b></div>
                            <div><span>Facturado</span><b id="licTotalFacturado">—</b></div>
                            <div><span>Diferencia</span><b id="licDiferencia">—</b></div>
                        </div>
                    </div>
                </fieldset>

                <div class="form-actions">
                    <button type="button" class="btn gray" onclick="limpiarFormularioLicencias()"><i class="fas fa-rotate-left"></i> Limpiar</button>
                    <button type="submit" class="btn yellow" id="licBtnGuardar" disabled><i class="fas fa-save"></i> Guardar mes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal: crear una sección nueva -->
<!-- Modal: el centro de costo de cada persona.
     El centro lo define Recursos Humanos y llega en su planilla, cruzado por el
     correo. Quien no esta en esa planilla sale en el Excel como "Sin centro de
     costo"; aca se le escribe y queda guardado por correo, asi que el mes
     siguiente ya viene resuelto. -->
<div class="modal-backdrop" id="modalCentrosLic" aria-hidden="true">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="modalTituloCentros" style="width:min(1020px,100%)">
        <div class="modal-head">
            <h3 id="modalTituloCentros"><i class="fas fa-sitemap"></i> Centros de costo <span class="muted" id="ccPeriodo"></span></h3>
            <button type="button" class="btn gray" onclick="cerrarCentrosLic()"><i class="fas fa-xmark"></i> Cerrar</button>
        </div>
        <div class="modal-body">
            <p class="hint" style="margin:0;font-size:12px;color:#333;font-weight:700;line-height:1.5">
                El centro de costo lo define Recursos Humanos y llega en su planilla, cruzado por el correo.
                A quien no est&aacute; en esa planilla el Excel lo deja en &laquo;Sin centro de costo&raquo;: casi siempre es
                un buz&oacute;n que no es de una persona, el segundo correo de alguien que s&iacute; tiene centro, o alguien que
                entr&oacute; despu&eacute;s. Escr&iacute;belo ac&aacute; y queda guardado por correo: el mes que viene ya viene resuelto.
            </p>

            <div class="cc-barra">
                <label><input type="checkbox" id="ccSoloSin" checked onchange="ccPintar()"> Mostrar solo los que no tienen centro</label>
                <input class="form-control" type="search" id="ccBuscar" placeholder="Buscar nombre o correo" oninput="ccPintar()">
                <span class="cc-resumen" id="ccResumen"></span>
            </div>

            <div class="cc-tabla-wrap">
                <table id="ccTabla">
                    <thead>
                        <tr>
                            <th>Usuario</th>
                            <th>Correo</th>
                            <th>Licencia(s)</th>
                            <th class="cc-val">Valor</th>
                            <th class="cc-centro">Centro de costo</th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
            <datalist id="ccConocidos"></datalist>

            <div class="form-actions">
                <button type="button" class="btn gray" onclick="cerrarCentrosLic()">Cerrar</button>
                <button type="button" class="btn yellow" id="ccGuardar" onclick="ccGuardar()" disabled><i class="fas fa-save"></i> Guardar centros</button>
            </div>
        </div>
    </div>
</div>
<div class="modal-backdrop" id="modalSeccion" aria-hidden="true">
    <div class="modal" role="dialog" aria-modal="true" style="width:min(620px,100%)">
        <div class="modal-head">
            <h3><i class="fas fa-plus"></i> Crear una sección</h3>
            <button type="button" class="btn gray" onclick="cerrarModalSeccion()"><i class="fas fa-xmark"></i> Cerrar</button>
        </div>
        <div class="modal-body">
            <p class="hint" style="margin:0 0 14px;font-size:13px;color:#111">
                Una sección sirve para <b>repartir una factura entre las sucursales</b>. Cada mes cargas el
                documento y escribes cuánto va a cada una; el sistema comprueba que la suma dé el total.
            </p>
            <form method="POST" id="formSeccion" autocomplete="off">
                <input type="hidden" name="accion" value="seccion_crear">
                <div class="form-grid">
                    <div class="full">
                        <label><span class="paso-num">1</span> Nombre de la sección</label>
                        <input class="form-control" type="text" name="sec_titulo" id="sec_titulo" required maxlength="120"
                               placeholder="Ej: Telefonía, Arriendos, Seguros">
                        <p class="hint">Es lo que va a decir la pestaña.</p>
                    </div>
                    <div>
                        <label><span class="paso-num">2</span> Ícono</label>
                        <select class="form-control" name="sec_icono" id="sec_icono">
                            <?php foreach ($iconosDisponibles as $clase => $nombreIcono): ?>
                                <option value="<?= h($clase) ?>"><?= h($nombreIcono) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label>Vista previa</label>
                        <div style="padding:9px 0"><span class="pestana-previa" id="secVistaPrevia"><i class="fas fa-file-invoice-dollar"></i> Nombre de la sección <b>0</b></span></div>
                    </div>
                    <div class="full">
                        <label><span class="paso-num">3</span> Explicación en una línea <span class="muted" style="text-transform:none;font-weight:700">— opcional</span></label>
                        <input class="form-control" type="text" name="sec_ayuda" id="sec_ayuda" maxlength="200"
                               placeholder="Ej: Reparte la boleta del plan de celulares por sucursal.">
                        <p class="hint">Aparece bajo las pestañas, para que cualquiera entienda de qué se trata.</p>
                    </div>
                </div>
                <div class="form-actions">
                    <button type="button" class="btn gray" onclick="cerrarModalSeccion()">Cancelar</button>
                    <button type="submit" class="btn yellow"><i class="fas fa-save"></i> Crear sección</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if ($puedeEditar): ?>
<?php /* =========================================================
         AGREGAR UNA FACTURA A UN MES YA GUARDADO

         Las facturas de los dos proveedores no llegan el mismo día. Antes había
         que borrar el mes y cargarlo de nuevo —y el candado del CSV de usuarios
         lo impedía—; con esto se le suma la factura al mes que ya existe.

         El desglose no se guarda: se recalcula cada vez que se pide la planilla,
         así que al agregar la factura los valores quedan al día solos.
         ========================================================= */ ?>
<div class="modal-backdrop" id="modalAgregarFacturaLic" aria-hidden="true">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="tituloAgregarFacturaLic">
        <div class="modal-head">
            <h2 id="tituloAgregarFacturaLic">
                <i class="fas fa-file-invoice-dollar"></i> Agregar factura al mes
                <span class="sub" id="subAgregarFacturaLic">Para cuando la factura del otro proveedor llega después.</span>
            </h2>
            <button type="button" class="modal-cerrar" onclick="cerrarAgregarFacturaLic()" title="Cerrar">&times;</button>
        </div>

        <form method="POST" id="formAgregarFacturaLic">
            <input type="hidden" name="accion" value="licms_agregar_factura">
            <input type="hidden" name="id" id="fcLicPeriodoId" value="">
            <input type="hidden" name="licms_fc_lineas" id="fcLicLineas" value="[]">

            <div class="modal-body">
                <div class="modal-field full">
                    <label for="fcLicArchivo">La factura del proveedor (PDF, Excel o CSV)</label>
                    <input class="form-control" type="file" id="fcLicArchivo" accept=".pdf,.xlsx,.xlsm,.csv">
                    <small id="fcLicHint" class="stl-hint">El sistema reconoce solo de quién es, su número y su fecha.</small>
                </div>

                <?php /* A la vista y editables. El PDF de Cloud SCP dice quien lo emite y
                         que numero tiene; la planilla de Claro no dice ninguna de las dos
                         cosas, y antes eso dejaba la carga trancada sin salida. */ ?>
                <div class="modal-field">
                    <label for="fcLicProveedor">De qué proveedor es</label>
                    <select class="form-control" name="licms_fc_proveedor" id="fcLicProveedor">
                        <option value="">— elige el proveedor —</option>
                        <?php foreach (proveedoresConocidosLicenciasMs($pdo) as $provOpt): ?>
                            <option value="<?= h($provOpt) ?>"><?= h($provOpt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="modal-field">
                    <label for="fcLicNumero">N° de factura</label>
                    <input class="form-control" type="text" name="licms_fc_numero" id="fcLicNumero" placeholder="Ej: 16544505">
                </div>
                <div class="modal-field">
                    <label for="fcLicFecha">Fecha de la factura</label>
                    <input class="form-control" type="date" name="licms_fc_fecha" id="fcLicFecha">
                </div>

                <?php /* Lo que se leyó, para revisarlo antes de guardar. */ ?>
                <div id="fcLicResumen" style="display:none;margin-top:12px">
                    <table class="gc-anexo-tabla" style="width:100%">
                        <thead>
                            <tr>
                                <th>Licencia</th>
                                <th style="text-align:right">Cantidad</th>
                                <th style="text-align:right">Valor neto</th>
                            </tr>
                        </thead>
                        <tbody id="fcLicFilas"></tbody>
                    </table>
                    <div id="fcLicTotales" class="stl-hint" style="margin-top:8px"></div>
                </div>
            </div>

            <div class="modal-pie">
                <span class="stl-hint">Se le suma a este mes: no borra nada de lo que ya está.</span>
                <span>
                    <button type="button" class="btn dark" onclick="cerrarAgregarFacturaLic()">Cancelar</button>
                    <button type="submit" class="btn yellow" id="fcLicGuardar" disabled>Agregar la factura</button>
                </span>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($puedeEditar): ?>
<?php /* =========================================================
         CARGAR EL CSV DE PRODUCTOS A UN MES YA GUARDADO

         El mes se puede guardar sin este archivo —la pantalla solo avisa—, y
         entonces no se sabe cuantas licencias compro cada proveedor. Eso
         importa cuando la factura no trae la cantidad, como la de Claro: sin
         el CSV de productos no hay de donde sacarla y el reparto sale mal.

         Se reemplaza, no se suma: es la foto completa del tenant.
         ========================================================= */ ?>
<div class="modal-backdrop" id="modalAgregarProductosLic" aria-hidden="true">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="tituloAgregarProductosLic">
        <div class="modal-head">
            <h2 id="tituloAgregarProductosLic">
                <i class="fas fa-box"></i> CSV de productos del mes
                <span class="sub" id="subAgregarProductosLic">Es el que dice de qué proveedor es cada licencia.</span>
            </h2>
            <button type="button" class="modal-cerrar" onclick="cerrarAgregarProductosLic()" title="Cerrar">&times;</button>
        </div>

        <form method="POST" id="formAgregarProductosLic" enctype="multipart/form-data">
            <input type="hidden" name="accion" value="licms_agregar_productos">
            <input type="hidden" name="id" id="prLicPeriodoId" value="">
            <input type="hidden" name="licms_pr_suscripciones" id="prLicSusc" value="[]">

            <div class="modal-body">
                <div class="modal-field full">
                    <label for="prLicArchivo">El CSV de productos del tenant</label>
                    <input class="form-control" type="file" name="licms_pr_archivo" id="prLicArchivo" accept=".csv,.xlsx,.xlsm,text/csv">
                    <small id="prLicHint" class="stl-hint">En el portal de Microsoft: Facturación &rarr; Productos &rarr; Exportar.</small>
                </div>

                <?php /* Lo que se leyó, para revisarlo antes de guardar. */ ?>
                <div id="prLicResumen" style="display:none;margin-top:12px">
                    <table class="gc-anexo-tabla" style="width:100%">
                        <thead>
                            <tr>
                                <th>Licencia</th>
                                <th>Quién la vende</th>
                                <th style="text-align:right">Compradas</th>
                                <th style="text-align:right">En uso</th>
                            </tr>
                        </thead>
                        <tbody id="prLicFilas"></tbody>
                    </table>
                    <div id="prLicTotales" class="stl-hint" style="margin-top:8px"></div>
                </div>
            </div>

            <div class="modal-pie">
                <span class="stl-hint">No toca las personas ni las facturas del mes: solo quién vende qué.</span>
                <span>
                    <button type="button" class="btn dark" onclick="cerrarAgregarProductosLic()">Cancelar</button>
                    <button type="submit" class="btn yellow" id="prLicGuardar" disabled>Guardar los productos</button>
                </span>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Modal: cargar la factura del mes y repartirla -->
<div class="modal-backdrop" id="modalFacturaSeccion" aria-hidden="true">
    <div class="modal" role="dialog" aria-modal="true">
        <div class="modal-head">
            <h3><i class="fas fa-file-invoice-dollar"></i> <span id="secFacturaTitulo">Nueva factura</span></h3>
            <button type="button" class="btn gray" onclick="cerrarModalFacturaSeccion()"><i class="fas fa-xmark"></i> Cerrar</button>
        </div>
        <div class="modal-body">
            <form method="POST" id="formFacturaSeccion" autocomplete="off" enctype="multipart/form-data">
                <input type="hidden" name="accion" value="seccion_factura_guardar">
                <input type="hidden" name="sec_id" id="sec_id">

                <div class="paso-uno">
                    <label><span class="paso-num">1</span> La factura</label>
                    <div class="form-grid">
                        <div>
                            <label>Proveedor</label>
                            <input class="form-control" type="text" name="sec_proveedor" placeholder="Quién factura">
                        </div>
                        <div>
                            <label>N° de factura</label>
                            <input class="form-control" type="text" name="sec_numero" placeholder="Ej: 12345">
                        </div>
                        <div>
                            <label>Fecha</label>
                            <input class="form-control" type="date" name="sec_fecha">
                        </div>
                        <div>
                            <label>Mes al que corresponde</label>
                            <input class="form-control" type="month" name="sec_periodo" id="sec_periodo">
                        </div>
                        <div>
                            <label>Monto total</label>
                            <input class="form-control" type="text" name="sec_monto" id="sec_monto" inputmode="numeric"
                                   placeholder="Ej: $1.200.000" oninput="formatearMontoSeccion(this)" required>
                        </div>
                        <div>
                            <label>Documento (PDF o imagen)</label>
                            <input class="form-control" type="file" name="sec_archivo" accept=".pdf,.jpg,.jpeg,.png">
                        </div>
                        <div class="full">
                            <label>Nota <span class="muted" style="text-transform:none;font-weight:700">— opcional</span></label>
                            <input class="form-control" type="text" name="sec_observacion" maxlength="200" placeholder="Algo que convenga recordar de esta factura">
                        </div>
                    </div>
                </div>

                <div style="margin-top:16px">
                    <label><span class="paso-num">2</span> Cuánto va a cada sucursal</label>
                    <p class="hint">Escribe lo que dice el documento. Las que no correspondan se dejan vacías.</p>
                    <div class="items-wrap" style="margin-top:6px;max-height:340px;overflow-y:auto">
                        <table class="stl-tabla">
                            <thead><tr><th>Sucursal</th><th style="width:110px">Personas</th><th style="width:180px">Monto</th></tr></thead>
                            <tbody>
                                <?php foreach ($sucursalesReparto as $sucursal): ?>
                                    <tr>
                                        <td><?= h($sucursal) ?></td>
                                        <td class="muted"><?= (int)($personasSucursal[normalizarTextoSeccion($sucursal)] ?? 0) ?></td>
                                        <td>
                                            <input class="form-control sec-monto-fila" type="text" inputmode="numeric"
                                                   name="sec_reparto[<?= h($sucursal) ?>]" placeholder="—"
                                                   oninput="formatearMontoSeccion(this); recalcularSeccion()">
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="stl-conc" id="secConciliacion">
                    <div id="secConcTexto"><i class="fas fa-circle-info"></i> Escribe el monto total y repártelo.</div>
                    <div class="stl-cifras">
                        <div><span>Total factura</span><b id="secTotalFactura">$0</b></div>
                        <div><span>Repartido</span><b id="secTotalRepartido">$0</b></div>
                        <div><span>Falta por repartir</span><b id="secFalta">$0</b></div>
                    </div>
                </div>

                <div class="form-actions">
                    <button type="button" class="btn gray" onclick="limpiarFacturaSeccion()"><i class="fas fa-rotate-left"></i> Limpiar</button>
                    <button type="submit" class="btn yellow" id="secBtnGuardar"><i class="fas fa-save"></i> Guardar factura</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php endif; ?>

<?php if ($puedeEditar): ?>
<script>
function setValCompra(id, value){
    const el = document.getElementById(id);
    if(el) el.value = (value === null || value === undefined) ? '' : value;
}

function abrirModalCompra(){
    const modal = document.getElementById('modalCompra');
    if(modal){ modal.classList.add('open'); modal.setAttribute('aria-hidden','false'); }
}
function cerrarModalCompra(){
    const modal = document.getElementById('modalCompra');
    if(modal){ modal.classList.remove('open'); modal.setAttribute('aria-hidden','true'); }
}
function abrirModalOc(){
    const modal = document.getElementById('modalOc');
    if(modal){ modal.classList.add('open'); modal.setAttribute('aria-hidden','false'); }
}
function cerrarModalOc(){
    const modal = document.getElementById('modalOc');
    if(modal){ modal.classList.remove('open'); modal.setAttribute('aria-hidden','true'); }
}

const SOLICITANTES_CONOCIDOS = <?= json_encode($SOLICITANTES_COMPRA, JSON_UNESCAPED_UNICODE) ?>;
const SUCURSALES_COMPRA = <?= json_encode(array_values($sucursalesLista), JSON_UNESCAPED_UNICODE) ?>;
const MOTIVOS_COMPRA  = <?= json_encode(motivosCompra(), JSON_UNESCAPED_UNICODE) ?>;

/* ---------- Editor de artículos ---------- */
function escaparCompra(t){
    return String(t === null || t === undefined ? '' : t)
        .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function opcionesCompra(lista, seleccionado){
    let html = '<option value="">—</option>';
    lista.forEach(function(v){
        html += '<option value="' + escaparCompra(v) + '"' + (String(v) === String(seleccionado || '') ? ' selected' : '') + '>' + escaparCompra(v) + '</option>';
    });
    return html;
}

function filaItemCompra(it){
    it = it || {};
    return '<tr>'
        + '<td><input class="form-control" type="number" min="1" name="item_cantidad[]" value="' + escaparCompra(it.cantidad || 1) + '"></td>'
        + '<td><input class="form-control" type="text" name="item_descripcion[]" value="' + escaparCompra(it.descripcion) + '" placeholder="Ej: Notebook Lenovo ThinkBook 14"></td>'
        + '<td><input class="form-control" type="text" name="item_precio[]" value="' + escaparCompra(it.precio ? milesCompra(it.precio) : '') + '" placeholder="0" inputmode="numeric" oninput="recalcularTotalCompra()"></td>'
        + '<td><select class="form-control" name="item_sucursal[]">' + opcionesCompra(SUCURSALES_COMPRA, it.sucursal) + '</select></td>'
        + '<td><select class="form-control" name="item_motivo[]">' + opcionesCompra(MOTIVOS_COMPRA, it.motivo) + '</select></td>'
        + '<td><input class="form-control" type="text" name="item_usuario[]" value="' + escaparCompra(it.usuario_final) + '" placeholder="Quién lo recibe"></td>'
        + '<td><button type="button" class="item-quitar" onclick="quitarItemCompra(this)" title="Quitar"><i class="fas fa-xmark"></i></button></td>'
        + '</tr>';
}

function agregarItemCompra(datos){
    const cuerpo = document.getElementById('itemsBody');
    if(!cuerpo) return;
    cuerpo.insertAdjacentHTML('beforeend', filaItemCompra(datos));
    recalcularTotalCompra();
}

function quitarItemCompra(btn){
    const fila = btn.closest('tr');
    if(fila) fila.remove();
    const cuerpo = document.getElementById('itemsBody');
    if(cuerpo && cuerpo.children.length === 0) agregarItemCompra();
    recalcularTotalCompra();
}

function cargarItemsCompra(lista){
    const cuerpo = document.getElementById('itemsBody');
    if(!cuerpo) return;
    cuerpo.innerHTML = '';
    if(!lista || !lista.length){ agregarItemCompra(); return; }
    lista.forEach(function(it){ cuerpo.insertAdjacentHTML('beforeend', filaItemCompra(it)); });
    recalcularTotalCompra();
}

function recalcularTotalCompra(){
    let neto = 0;
    document.querySelectorAll('#itemsBody input[name="item_precio[]"]').forEach(function(inp){
        const n = parseInt(String(inp.value || '').replace(/\D/g,''), 10);
        if(!isNaN(n)) neto += n;
    });
    const iva = Math.round(neto * 0.19);
    const escribir = function(id, valor){
        const el = document.getElementById(id);
        if(el) el.textContent = '$' + (valor > 0 ? milesCompra(valor) : '0');
    };
    escribir('montoCalculado', neto);
    escribir('ivaCalculado', iva);
    escribir('totalConIva', neto + iva);
}

/* Con "Otro" aparece el campo para escribir el nombre. */
function alternarSolicitanteOtro(){
    const sel  = document.getElementById('solicitante_opcion');
    const otro = document.getElementById('solicitante_otro');
    if(!sel || !otro) return;
    const esOtro = (sel.value === 'Otro');
    otro.style.display = esOtro ? 'block' : 'none';
    if(!esOtro) otro.value = '';
    else otro.focus();
}

/* Deja el selector en el valor guardado; si no está en la lista, usa "Otro". */
function cargarSolicitante(valor){
    const nombre = String(valor || '').trim();
    if(nombre !== '' && SOLICITANTES_CONOCIDOS.indexOf(nombre) === -1){
        setValCompra('solicitante_opcion', 'Otro');
        setValCompra('solicitante_otro', nombre);
    } else {
        setValCompra('solicitante_opcion', nombre);
        setValCompra('solicitante_otro', '');
    }
    const sel  = document.getElementById('solicitante_opcion');
    const otro = document.getElementById('solicitante_otro');
    if(sel && otro) otro.style.display = (sel.value === 'Otro') ? 'block' : 'none';
}

/* El resto del formulario se habilita recién cuando hay cotización. */
function bloqueoCamposCompra(bloquear){
    const campos = document.getElementById('camposCompra');
    const aviso  = document.getElementById('avisoBloqueo');
    const btn    = document.getElementById('btnGuardarCompra');
    const caja   = document.querySelector('.paso-uno');
    if(campos) campos.disabled = !!bloquear;
    if(btn)    btn.disabled = !!bloquear;
    if(aviso)  aviso.classList.toggle('oculto', !bloquear);
    if(caja)   caja.classList.toggle('listo', !bloquear);
}

function limpiarFormularioCompra(){
    const form = document.getElementById('formCompra');
    if(form) form.reset();
    setValCompra('id','');
    const titulo = document.getElementById('modalTituloCompra');
    if(titulo) titulo.innerHTML = '<i class="fas fa-cart-shopping"></i> Nueva compra';
    const btnEliminar = document.getElementById('btnEliminarCompra');
    if(btnEliminar) btnEliminar.style.display = 'none';
    const hint = document.getElementById('hintCotizacion');
    if(hint) hint.textContent = 'Súbela primero: si es un PDF se leen solos el proveedor, el monto y la fecha.';
    const inputArchivo = document.getElementById('archivo_cotizacion');
    if(inputArchivo) inputArchivo.required = true;   // obligatoria al crear
    cargarSolicitante('');
    cargarItemsCompra([]);
    bloqueoCamposCompra(true);
}

function abrirNuevaCompra(){
    limpiarFormularioCompra();
    abrirModalCompra();
}

function editarCompra(btn){
    const data = JSON.parse(btn.dataset.record || '{}');
    setValCompra('id', data.id);
    cargarItemsCompra(data.items);
    setValCompra('proveedor', data.proveedor);
    cargarSolicitante(data.solicitante);
    setValCompra('fecha_cotizacion', data.fecha_cotizacion);
    setValCompra('observaciones', data.observaciones);
    const titulo = document.getElementById('modalTituloCompra');
    if(titulo) titulo.innerHTML = '<i class="fas fa-pen"></i> Editar compra';
    const btnEliminar = document.getElementById('btnEliminarCompra');
    if(btnEliminar) btnEliminar.style.display = 'inline-flex';
    const hint = document.getElementById('hintCotizacion');
    if(hint) hint.textContent = data.tiene_cotizacion
        ? 'Ya hay una cotización guardada. Si subes otra, reemplaza a la anterior.'
        : 'Esta compra no tiene cotización adjunta. Puedes subirla ahora.';
    // Al editar no se bloquea nada: el registro ya existe.
    const inputArchivo = document.getElementById('archivo_cotizacion');
    if(inputArchivo) inputArchivo.required = false;
    bloqueoCamposCompra(false);
    abrirModalCompra();
}

/* Sin número de OC no se puede guardar: el botón queda apagado.
   (Los espacios en blanco no cuentan como número.) */
function validarNumeroOc(){
    const numero = valorDeCampo('numero_oc');
    const btn = document.getElementById('btnGuardarOc');
    const hint = document.getElementById('hintNumeroOc');
    const camposBloqueados = (document.getElementById('camposOc') || {}).disabled;
    if(btn) btn.disabled = (numero === '' || !!camposBloqueados);
    if(hint){
        hint.textContent = numero === ''
            ? 'Obligatorio para poder guardar.'
            : 'Listo, ya puedes guardar la OC.';
    }
}

/* El número y la fecha se habilitan cuando ya hay documento de OC. */
function bloqueoCamposOc(bloquear){
    const campos = document.getElementById('camposOc');
    const aviso  = document.getElementById('avisoBloqueoOc');
    const caja   = document.getElementById('pasoUnoOc');
    if(campos) campos.disabled = !!bloquear;
    if(aviso)  aviso.classList.toggle('oculto', !bloquear);
    if(caja)   caja.classList.toggle('listo', !bloquear);
    validarNumeroOc();
}

/* Al subir el documento se intenta leer fecha y número. */
const inputArchivoOc = document.getElementById('archivo_oc');
if(inputArchivoOc){
    inputArchivoOc.addEventListener('change', function(){
        const hint = document.getElementById('hintOc');
        const archivo = this.files && this.files[0];

        if(!archivo){
            if(valorDeCampo('numero_oc') === '') bloqueoCamposOc(true);
            return;
        }

        bloqueoCamposOc(false);
        if(!hint) return;
        hint.textContent = 'Leyendo el documento...';

        const envio = new FormData();
        envio.append('archivo', archivo);
        fetch('analizar_oc.php', {method: 'POST', body: envio, cache: 'no-store'})
            .then(function(r){ return r.json(); })
            .then(function(res){
                if(!res || !res.ok){
                    hint.textContent = (res && res.error) ? res.error : 'No se pudo leer el documento. Completa los datos a mano.';
                    return;
                }
                const d = res.datos || {};
                const puestos = [];
                if(d.numero_oc && valorDeCampo('numero_oc') === ''){
                    setValCompra('numero_oc', d.numero_oc); puestos.push('número de OC');
                }
                if(d.fecha && valorDeCampo('fecha_oc') === ''){
                    setValCompra('fecha_oc', d.fecha); puestos.push('fecha');
                }
                validarNumeroOc();
                let msg = puestos.length ? ('Se completó solo: ' + puestos.join(', ') + '.') : '';
                if(res.aviso) msg += (msg ? ' ' : '') + res.aviso;
                hint.textContent = msg || 'Documento cargado. Completa el número de la OC.';
            })
            .catch(function(){
                hint.textContent = 'No se pudo leer el documento. Completa los datos a mano.';
            });
    });
}

function abrirAsignarOc(btn){
    const data = JSON.parse(btn.dataset.oc || '{}');
    setValCompra('oc_id', data.id);
    setValCompra('estado_id', data.id);
    setValCompra('numero_oc', data.numero_oc);
    setValCompra('fecha_oc', data.fecha_oc);
    const detalle = document.getElementById('ocDetalle');
    if(detalle) detalle.textContent = data.detalle || '';
    const hint = document.getElementById('hintOc');
    const inputDoc = document.getElementById('archivo_oc');
    if(inputDoc){
        inputDoc.value = '';
        inputDoc.required = !data.tiene_oc;   // si ya hay documento, no se exige de nuevo
    }
    if(hint) hint.textContent = data.tiene_oc
        ? 'Ya hay un documento de OC guardado. Si subes otro, reemplaza al anterior.'
        : 'Súbelo primero: se completa sola la fecha del documento.';
    // Si ya tiene documento o número, los campos quedan abiertos.
    bloqueoCamposOc(!data.tiene_oc && !String(data.numero_oc || '').trim());
    abrirModalOc();
}

document.addEventListener('keydown', function(ev){
    if(ev.key === 'Escape'){ cerrarModalCompra(); cerrarModalOc(); }
});

/* ----------------------------------------------------------
   Al elegir la cotización en PDF se intenta leer sola:
   proveedor, monto, fecha, folio y RUT. Solo rellena los campos
   que estén vacíos, para no pisar lo que ya escribiste.
   ---------------------------------------------------------- */
function valorDeCampo(id){
    const el = document.getElementById(id);
    return el ? String(el.value || '').trim() : '';
}

function milesCompra(n){
    const limpio = String(n || '').replace(/\D/g, '');
    return limpio === '' ? '' : limpio.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
}

const inputCotizacion = document.getElementById('archivo_cotizacion');
if(inputCotizacion){
    inputCotizacion.addEventListener('change', function(){
        const hint = document.getElementById('hintCotizacion');
        const archivo = this.files && this.files[0];

        if(!archivo){
            // Quitó el archivo: si es una compra nueva, vuelve a bloquearse.
            if(valorDeCampo('id') === '') bloqueoCamposCompra(true);
            return;
        }

        // Con la cotización cargada ya se puede llenar el resto,
        // se haya podido leer el PDF o no.
        bloqueoCamposCompra(false);
        if(!hint) return;

        if(!/\.pdf$/i.test(archivo.name)){
            hint.textContent = 'Es una imagen: no se puede leer sola, completa los campos a mano.';
            return;
        }

        hint.textContent = 'Leyendo la cotización...';
        const datosEnvio = new FormData();
        datosEnvio.append('archivo', archivo);

        fetch('analizar_cotizacion.php', {method: 'POST', body: datosEnvio, cache: 'no-store'})
            .then(function(r){ return r.json(); })
            .then(function(res){
                if(!res || !res.ok){
                    hint.textContent = (res && res.error) ? res.error : 'No se pudo leer el PDF. Completa los campos a mano.';
                    return;
                }
                const d = res.datos || {};
                const puestos = [];

                // Los artículos se cargan solo si aún no hay ninguno escrito.
                const cuerpoItems = document.getElementById('itemsBody');
                const yaHayItems = cuerpoItems && Array.from(cuerpoItems.querySelectorAll('input[name="item_descripcion[]"]'))
                    .some(function(i){ return String(i.value || '').trim() !== ''; });
                if(d.items && d.items.length && !yaHayItems){
                    cargarItemsCompra(d.items);
                    puestos.push(d.items.length + (d.items.length === 1 ? ' artículo' : ' artículos'));
                }
                if(d.proveedor && valorDeCampo('proveedor') === ''){
                    setValCompra('proveedor', d.proveedor); puestos.push('proveedor');
                }
                if(d.fecha && valorDeCampo('fecha_cotizacion') === ''){
                    setValCompra('fecha_cotizacion', d.fecha); puestos.push('fecha');
                }

                // El folio y el RUT no tienen campo propio: quedan anotados.
                const extras = [];
                if(d.folio) extras.push('Cotización N° ' + d.folio);
                if(d.rut) extras.push('RUT proveedor ' + d.rut);
                if(extras.length && valorDeCampo('observaciones') === ''){
                    setValCompra('observaciones', extras.join(' · '));
                    puestos.push(d.folio ? 'folio' : 'RUT');
                }

                let mensaje = puestos.length
                    ? 'Se completó solo: ' + puestos.join(', ') + '. Revisa que esté correcto antes de guardar.'
                    : 'No se reconocieron datos nuevos en el PDF (o ya los tenías escritos).';
                if(res.aviso) mensaje += ' ' + res.aviso;
                hint.textContent = mensaje;
            })
            .catch(function(){
                hint.textContent = 'No se pudo analizar el PDF. Completa los campos a mano.';
            });
    });
}

/* ==========================================================
   STARLINK
   ========================================================== */
const STL_SUCURSALES = <?= json_encode($sucursalesStl, JSON_UNESCAPED_UNICODE) ?>;
const STL_TOLERANCIA = <?= (int)STARLINK_TOLERANCIA ?>;
let stlEstado = {lineas: [], hash: '', totalPdf: 0, parseoOk: true, sucursales: STL_SUCURSALES};

function pesosStl(n){
    const v = Math.round(Number(n) || 0);
    return '$' + v.toLocaleString('es-CL');
}

/* Deja el monto escrito como plata ($1.214.008) sin estorbar al escribir:
   se cuentan los dígitos que había antes del cursor para devolverlo a su
   sitio después de meter los puntos. */
function formatearMontoStarlink(campo){
    const antes = campo.value;
    const corte = (campo.selectionStart === null) ? antes.length : campo.selectionStart;
    const digitosAntes = antes.slice(0, corte).replace(/\D/g, '').length;

    const digitos = antes.replace(/\D/g, '');
    campo.value = digitos === '' ? '' : '$' + milesCompra(digitos);

    let pos = campo.value.length;
    if(digitosAntes === 0){
        pos = campo.value.length ? 1 : 0;   // justo después del signo
    } else {
        let vistos = 0;
        for(let i = 0; i < campo.value.length; i++){
            if(/\d/.test(campo.value[i])) vistos++;
            if(vistos === digitosAntes){ pos = i + 1; break; }
        }
    }
    try { campo.setSelectionRange(pos, pos); } catch(e){}

    conciliarStarlink();
}

/* Abre y cierra la fila con el detalle por sucursal de un mes ya guardado. */
function verDesgloseStarlink(id){
    const fila = document.getElementById('stlDetalle' + id);
    if(!fila) return;
    fila.style.display = (fila.style.display === 'none' || fila.style.display === '') ? 'table-row' : 'none';
}

function abrirModalStarlink(){
    const m = document.getElementById('modalStarlink');
    if(!m) return;
    m.classList.add('open');
    m.setAttribute('aria-hidden','false');
}

function cerrarModalStarlink(){
    const m = document.getElementById('modalStarlink');
    if(!m) return;
    m.classList.remove('open');
    m.setAttribute('aria-hidden','true');
}

function limpiarFormularioStarlink(){
    const f = document.getElementById('formStarlink');
    if(f) f.reset();
    stlEstado = {lineas: [], hash: '', totalPdf: 0, parseoOk: true, sucursales: STL_SUCURSALES};
    ['stl_lineas','stl_hash','stl_recibo','stl_cuenta','stl_fecha_recibo','stl_total_pdf'].forEach(function(id){
        setValCompra(id, '');
    });
    const cuerpo = document.querySelector('#stlTablaDesglose tbody');
    if(cuerpo) cuerpo.innerHTML = '';
    const pend = document.getElementById('stlPendientes');
    if(pend){ pend.classList.add('oculto'); document.getElementById('stlPendientesLista').innerHTML = ''; }
    bloqueoCamposStarlink(true);
    const hint = document.getElementById('stlHintDesglose');
    if(hint) hint.textContent = 'Es el PDF que se baja de la cuenta Starlink. De ahí sale el gasto de cada sucursal.';
    const hintF = document.getElementById('stlHintFactura');
    if(hintF) hintF.textContent = 'Si la subes se leen solos el número, la fecha y el monto. También puedes escribirlos a mano.';
    const paso = document.getElementById('stlPasoUno');
    if(paso) paso.classList.remove('listo');
    conciliarStarlink();
}

function bloqueoCamposStarlink(bloquear){
    const campos = document.getElementById('stlCampos');
    const aviso  = document.getElementById('stlAvisoBloqueo');
    const paso   = document.getElementById('stlPasoUno');
    if(campos) campos.disabled = !!bloquear;
    if(aviso) aviso.classList.toggle('oculto', !bloquear);
    if(paso) paso.classList.toggle('listo', !bloquear);
}

/* Agrupa por sucursal igual que agruparPorSucursalStarlink() en el servidor. */
function agruparStarlink(lineas){
    const mapa = {};
    lineas.forEach(function(l){
        const sucursal = String(l.sucursal || '').trim();
        const clave = sucursal !== '' ? sucursal.toLowerCase() : '__sin__';
        if(!mapa[clave]) mapa[clave] = {sucursal: sucursal !== '' ? sucursal : 'Sin nombre', kits: {}, importe: 0};
        const kit = String(l.kit || '').trim();
        if(kit !== '') mapa[clave].kits[kit] = true;
        mapa[clave].importe += Number(l.importe) || 0;
    });
    const salida = Object.keys(mapa).map(function(k){
        return {sucursal: mapa[k].sucursal, antenas: Object.keys(mapa[k].kits).length, importe: mapa[k].importe};
    });
    // "Sin asignar" al final; el resto alfabético, como la planilla.
    salida.sort(function(a,b){
        const aSin = a.sucursal === 'Sin nombre' ? 1 : 0;
        const bSin = b.sucursal === 'Sin nombre' ? 1 : 0;
        if(aSin !== bSin) return aSin - bSin;
        return a.sucursal.localeCompare(b.sucursal, 'es');
    });
    return salida;
}

function pintarDesgloseStarlink(){
    const cuerpo = document.querySelector('#stlTablaDesglose tbody');
    if(!cuerpo) return;
    const grupos = agruparStarlink(stlEstado.lineas);
    let total = 0, antenas = 0;
    let html = '';
    grupos.forEach(function(g){
        total += g.importe;
        antenas += g.antenas;
        const sinAsignar = g.sucursal === 'Sin nombre';
        html += '<tr' + (sinAsignar ? ' style="color:#b91c1c"' : '') + '>'
              + '<td>' + escaparStl(g.sucursal) + '</td>'
              + '<td>' + g.antenas + '</td>'
              + '<td>' + pesosStl(g.importe) + '</td></tr>';
    });
    html += '<tr class="stl-total"><td>Totales</td><td>' + antenas + '</td><td>' + pesosStl(total) + '</td></tr>';
    cuerpo.innerHTML = html;
    setValCompra('stl_lineas', JSON.stringify(stlEstado.lineas));
}

function escaparStl(t){
    return String(t === null || t === undefined ? '' : t)
        .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

/* Antenas que el recibo no nombró: se escriben a mano. Las sugerencias son
   nombres ya vistos en recibos anteriores, no sucursales del sistema. */
function pintarPendientesStarlink(sinResolver){
    const caja = document.getElementById('stlPendientes');
    const lista = document.getElementById('stlPendientesLista');
    if(!caja || !lista) return;

    if(!sinResolver || !sinResolver.length){
        caja.classList.add('oculto');
        lista.innerHTML = '';
        return;
    }
    const sugerencias = (stlEstado.sucursales || [])
        .map(function(s){ return '<option value="' + escaparStl(s) + '"></option>'; }).join('');

    lista.innerHTML = '<datalist id="stlNombresVistos">' + sugerencias + '</datalist>'
        + sinResolver.map(function(p){
            const desc = String(p.descripcion || '').trim();
            return '<div class="stl-kit">'
                 + '<div><b class="mono">' + escaparStl(p.kit || '(sin KIT)') + '</b>'
                 + (desc !== '' ? '<span class="muted" style="display:block;font-size:11px">' + escaparStl(desc.slice(0, 70)) + '</span>' : '')
                 + '</div>'
                 + '<input class="form-control" type="text" list="stlNombresVistos" placeholder="Escribe a qué corresponde"'
                 + ' data-kit="' + escaparStl(p.kit) + '" oninput="asignarKitStarlink(this)">'
                 + '</div>';
        }).join('');
    caja.classList.remove('oculto');
}

function asignarKitStarlink(campo){
    const kit = campo.getAttribute('data-kit') || '';
    const nombre = String(campo.value || '').trim();
    stlEstado.lineas.forEach(function(l){
        if(String(l.kit || '') === kit) l.sucursal = nombre;
    });
    pintarDesgloseStarlink();
    conciliarStarlink();
}

/* Los tres números: A (suma de líneas), B (total del PDF) y C (la factura). */
function conciliarStarlink(){
    const franja  = document.getElementById('stlConciliacion');
    const texto   = document.getElementById('stlConcTexto');
    const boton   = document.getElementById('stlBtnGuardar');
    if(!franja || !texto || !boton) return;

    let total = 0;
    stlEstado.lineas.forEach(function(l){ total += Number(l.importe) || 0; });
    const facturado = stlEstado.lineas.length
        ? Number(String(document.getElementById('stl_factura_monto').value || '').replace(/[^\d]/g, ''))
        : 0;
    const hayFactura = String(document.getElementById('stl_factura_monto').value || '').trim() !== '';
    const faltan = stlEstado.lineas.filter(function(l){ return String(l.sucursal || '').trim() === ''; }).length;

    document.getElementById('stlTotalDesglose').textContent = pesosStl(total);
    document.getElementById('stlTotalFactura').textContent = hayFactura ? pesosStl(facturado) : '—';

    franja.classList.remove('ok','mal');
    let puedeGuardar = stlEstado.lineas.length > 0;

    if(!stlEstado.lineas.length){
        texto.innerHTML = '<i class="fas fa-circle-info"></i> Sube el recibo para ver el total.';
        document.getElementById('stlDiferencia').textContent = '—';
    } else if(!stlEstado.parseoOk){
        // A vs B no calza: el PDF no se leyó bien, no tiene sentido guardarlo.
        franja.classList.add('mal');
        texto.innerHTML = '<i class="fas fa-circle-exclamation"></i> El PDF dice ' + pesosStl(stlEstado.totalPdf)
                        + ' pero las líneas suman ' + pesosStl(total) + '. El recibo no se leyó completo: revísalo.';
        document.getElementById('stlDiferencia').textContent = pesosStl(Math.abs(stlEstado.totalPdf - total));
        puedeGuardar = false;
    } else if(faltan > 0){
        franja.classList.add('mal');
        texto.innerHTML = '<i class="fas fa-triangle-exclamation"></i> Quedan ' + faltan
                        + ' línea(s) sin nombre. El desglose es justamente lo que se quiere: complétalas antes de guardar.';
        document.getElementById('stlDiferencia').textContent = '—';
        puedeGuardar = false;
    } else if(!hayFactura){
        texto.innerHTML = '<i class="fas fa-circle-info"></i> Desglose listo: ' + agruparStarlink(stlEstado.lineas).length
                        + ' ubicación(es). Pon el monto facturado para comprobar que cuadre.';
        document.getElementById('stlDiferencia').textContent = '—';
    } else {
        const dif = Math.abs(total - facturado);
        document.getElementById('stlDiferencia').textContent = pesosStl(dif);
        if(dif <= STL_TOLERANCIA){
            franja.classList.add('ok');
            texto.innerHTML = '<i class="fas fa-circle-check"></i> Cuadra con la factura'
                            + (dif > 0 ? ' (diferencia de ' + pesosStl(dif) + ', dentro de la tolerancia)' : '') + '.';
        } else {
            franja.classList.add('mal');
            texto.innerHTML = '<i class="fas fa-triangle-exclamation"></i> No cuadra: sobran o faltan ' + pesosStl(dif)
                            + '. Se puede guardar igual, queda marcado para revisar.';
        }
    }

    boton.disabled = !puedeGuardar;
}

/* Paso 1: el recibo con el desglose. */
const stlInputDesglose = document.getElementById('stl_archivo_desglose');
if(stlInputDesglose){
    stlInputDesglose.addEventListener('change', function(){
        const hint = document.getElementById('stlHintDesglose');
        const archivo = this.files && this.files[0];
        if(!archivo){
            stlEstado.lineas = [];
            bloqueoCamposStarlink(true);
            pintarDesgloseStarlink();
            conciliarStarlink();
            return;
        }
        hint.textContent = 'Leyendo el recibo...';
        const envio = new FormData();
        envio.append('archivo', archivo);
        envio.append('tipo', 'desglose');

        fetch('analizar_starlink.php', {method: 'POST', body: envio, cache: 'no-store'})
            .then(function(r){ return r.json(); })
            .then(function(res){
                if(!res || !res.ok){
                    hint.textContent = (res && res.error) ? res.error : 'No se pudo leer el PDF.';
                    stlEstado.lineas = [];
                    bloqueoCamposStarlink(true);
                    pintarDesgloseStarlink();
                    conciliarStarlink();
                    return;
                }
                if(res.ya_importado){
                    hint.textContent = 'Este mismo recibo ya está importado (período ' + (res.ya_importado.periodo || '?') + '). Sube otro.';
                    stlEstado.lineas = [];
                    bloqueoCamposStarlink(true);
                    pintarDesgloseStarlink();
                    conciliarStarlink();
                    return;
                }

                stlEstado.lineas    = res.lineas || [];
                stlEstado.hash      = res.hash || '';
                stlEstado.totalPdf  = Number(res.total_pdf) || 0;
                stlEstado.parseoOk  = res.parseo_ok !== false;
                if(res.sucursales && res.sucursales.length) stlEstado.sucursales = res.sucursales;

                setValCompra('stl_hash', stlEstado.hash);
                setValCompra('stl_recibo', res.recibo_numero || '');
                setValCompra('stl_cuenta', res.cuenta || '');
                setValCompra('stl_fecha_recibo', res.fecha_recibo || '');
                setValCompra('stl_total_pdf', stlEstado.totalPdf);

                bloqueoCamposStarlink(false);
                pintarPendientesStarlink(res.sin_resolver || []);
                pintarDesgloseStarlink();
                conciliarStarlink();

                const partes = [stlEstado.lineas.length + ' línea(s) leídas'];
                if(res.recibo_numero) partes.push('recibo ' + res.recibo_numero);
                if(res.periodo) partes.push('período ' + res.periodo);
                hint.textContent = partes.join(' · ') + '.';
            })
            .catch(function(){
                hint.textContent = 'No se pudo analizar el PDF. Revisa que sea el recibo de Starlink.';
                stlEstado.lineas = [];
                bloqueoCamposStarlink(true);
                pintarDesgloseStarlink();
                conciliarStarlink();
            });
    });
}

/* Paso 3: la factura del proveedor, para conciliar. */
const stlInputFactura = document.getElementById('stl_archivo_factura');
if(stlInputFactura){
    stlInputFactura.addEventListener('change', function(){
        const hint = document.getElementById('stlHintFactura');
        const archivo = this.files && this.files[0];
        if(!archivo || !hint) return;

        hint.textContent = 'Leyendo la factura...';
        const envio = new FormData();
        envio.append('archivo', archivo);
        envio.append('tipo', 'factura');

        fetch('analizar_starlink.php', {method: 'POST', body: envio, cache: 'no-store'})
            .then(function(r){ return r.json(); })
            .then(function(res){
                if(!res || !res.ok){
                    hint.textContent = (res && res.error) ? res.error : 'No se pudo leer la factura. Escribe los datos a mano.';
                    return;
                }
                const puestos = [];
                if(res.factura_numero){ setValCompra('stl_factura_numero', res.factura_numero); puestos.push('número'); }
                if(res.factura_fecha){  setValCompra('stl_factura_fecha', res.factura_fecha);   puestos.push('fecha'); }
                if(res.factura_monto){  setValCompra('stl_factura_monto', pesosStl(res.factura_monto)); puestos.push('monto'); }
                hint.textContent = puestos.length
                    ? 'Se completó solo: ' + puestos.join(', ') + '. Revísalo antes de guardar.'
                    : 'No se reconocieron los datos de la factura. Escríbelos a mano.';
                conciliarStarlink();
            })
            .catch(function(){
                hint.textContent = 'No se pudo analizar la factura. Escribe los datos a mano.';
            });
    });
}

/* ==========================================================
   LICENCIAS MICROSOFT
   ========================================================== */
const LIC_SUCURSALES = <?= json_encode($sucursalesLic, JSON_UNESCAPED_UNICODE) ?>;
const LIC_TIPOS = <?= json_encode(array_values($catalogoLicPagina['tipos']), JSON_UNESCAPED_UNICODE) ?>;
<?php /* Los proveedores que ya se conocen. Sirven para que el desplegable de la
         factura tenga algo aunque todavía no se haya subido el CSV de productos:
         antes decía "Sin proveedores" y la factura no se podía leer. */ ?>
const LIC_PROVEEDORES = <?= json_encode(array_values(array_unique(array_values($catalogoLicPagina['proveedores'] ?? []))), JSON_UNESCAPED_UNICODE) ?>;
const LIC_TOLERANCIA = <?= (int)LICMS_TOLERANCIA ?>;

let licEstado = {
    lineas: [],          // una por usuario y licencia
    suscripciones: [],   // del CSV de productos: quién vende qué
    facturas: [],        // lo que se escribe a mano
    hash: '',
    sucursales: LIC_SUCURSALES,
    tipos: LIC_TIPOS,
};

/* Abre y cierra el detalle de un mes ya guardado. */
function verDesgloseLicencias(id){
    const fila = document.getElementById('licDetalle' + id);
    if(!fila) return;
    fila.style.display = (fila.style.display === 'none' || fila.style.display === '') ? 'table-row' : 'none';
}

/* ==========================================================
   EL CENTRO DE COSTO DE CADA PERSONA

   Sale de la planilla de Recursos Humanos, cruzada por el correo. A quien no
   esta en esa planilla el Excel lo deja en "Sin centro de costo". Aca se le
   escribe y queda guardado POR CORREO —no por mes—, asi que el mes siguiente
   ya viene resuelto y no hay que volver a escribirlo.

   Solo salen las personas que van por centro de costo: Casa Matriz y Sala de
   Ventas. Las demas sucursales se cargan por sucursal y no tienen centro.
   ========================================================== */
let ccPersonas = [];

function ccEsc(s){
    return String(s === null || s === undefined ? '' : s)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;')
        .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function abrirCentrosLic(id, periodo){
    const m = document.getElementById('modalCentrosLic');
    if(!m) return;
    ccPersonas = [];
    m.classList.add('open');
    m.setAttribute('aria-hidden', 'false');
    document.getElementById('ccPeriodo').textContent = periodo ? '· ' + periodo : '';
    document.getElementById('ccBuscar').value = '';
    document.getElementById('ccResumen').textContent = '';
    document.getElementById('ccGuardar').disabled = true;
    document.querySelector('#ccTabla tbody').innerHTML = '<tr><td colspan="5" class="cc-vacio">Cargando…</td></tr>';

    fetch('centros_licencias_ms.php?periodo_id=' + encodeURIComponent(id), {credentials: 'same-origin'})
        .then(function(r){ return r.json(); })
        .then(function(res){
            const cuerpo = document.querySelector('#ccTabla tbody');
            if(!res.ok){
                cuerpo.innerHTML = '<tr><td colspan="5" class="cc-vacio">' + ccEsc(res.error || 'No se pudo leer.') + '</td></tr>';
                return;
            }
            /* "escrito" es lo que se esta editando; "centro" es lo que hay guardado.
               Comparando los dos se sabe que falta por guardar. */
            ccPersonas = (res.personas || []).map(function(p){ p.escrito = p.centro; return p; });
            document.getElementById('ccConocidos').innerHTML =
                (res.conocidos || []).map(function(c){ return '<option value="' + ccEsc(c) + '">'; }).join('');
            /* Si no falta ninguno, se muestran todos: no tendria sentido abrir en vacio. */
            document.getElementById('ccSoloSin').checked = (res.sin_centro || 0) > 0;
            document.getElementById('ccGuardar').disabled = false;
            ccPintar();
        })
        .catch(function(){
            document.querySelector('#ccTabla tbody').innerHTML =
                '<tr><td colspan="5" class="cc-vacio">No se pudo leer la lista.</td></tr>';
        });
}

function cerrarCentrosLic(){
    const m = document.getElementById('modalCentrosLic');
    if(!m) return;
    m.classList.remove('open');
    m.setAttribute('aria-hidden', 'true');
}

function ccPintar(){
    const soloSin = document.getElementById('ccSoloSin').checked;
    const busca   = (document.getElementById('ccBuscar').value || '').trim().toLowerCase();
    const cuerpo  = document.querySelector('#ccTabla tbody');

    const filas = ccPersonas.filter(function(p){
        if(soloSin && String(p.escrito || '').trim() !== '') return false;
        if(busca){
            const texto = (p.nombre + ' ' + p.correo + ' ' + (p.escrito || '')).toLowerCase();
            if(texto.indexOf(busca) === -1) return false;
        }
        return true;
    });

    cuerpo.innerHTML = filas.length ? filas.map(function(p){
        const sin    = String(p.escrito || '').trim() === '';
        const tocado = String(p.escrito || '') !== String(p.centro || '');
        return '<tr class="' + (sin ? 'cc-sin' : '') + (tocado ? ' cc-tocado' : '') + '">'
             + '<td title="' + ccEsc(p.nombre) + '">' + ccEsc(p.nombre || '—') + '</td>'
             + '<td title="' + ccEsc(p.correo) + '">' + ccEsc(p.correo) + '</td>'
             + '<td title="' + ccEsc(p.licencias) + '">' + ccEsc(p.licencias) + '</td>'
             + '<td class="cc-val">' + milesCompra(p.valor) + '</td>'
             + '<td class="cc-centro"><input class="cc-input" type="text" list="ccConocidos"'
             + ' value="' + ccEsc(p.escrito) + '" placeholder="Escribe el centro"'
             + ' data-correo="' + ccEsc(p.correo) + '" oninput="ccEscribir(this)"></td>'
             + '</tr>';
    }).join('')
    : '<tr><td colspan="5" class="cc-vacio">' + (soloSin ? 'Ninguno quedó sin centro de costo.' : 'Nada que mostrar.') + '</td></tr>';

    ccResumenPintar();
}

function ccResumenPintar(){
    const sin = ccPersonas.filter(function(p){ return String(p.escrito || '').trim() === ''; }).length;
    const porGuardar = ccPersonas.filter(function(p){ return String(p.escrito || '') !== String(p.centro || ''); }).length;
    document.getElementById('ccResumen').innerHTML =
        '<b>' + ccPersonas.length + '</b> persona(s) · <b>' + sin + '</b> sin centro'
      + (porGuardar ? ' · <b style="color:#b45309">' + porGuardar + ' por guardar</b>' : '');
}

/* Se anota lo escrito sin repintar la tabla: repintar mientras se escribe
   perderia el foco y la letra a medio escribir. */
function ccEscribir(inp){
    const correo = inp.getAttribute('data-correo');
    const p = ccPersonas.find(function(x){ return x.correo === correo; });
    if(!p) return;
    p.escrito = inp.value;
    const tr = inp.closest('tr');
    if(tr){
        tr.classList.toggle('cc-tocado', String(p.escrito || '') !== String(p.centro || ''));
        tr.classList.toggle('cc-sin', String(p.escrito || '').trim() === '');
    }
    ccResumenPintar();
}

function ccGuardar(){
    const cambios = ccPersonas.filter(function(p){
        return String(p.escrito || '').trim() !== String(p.centro || '').trim();
    });
    if(!cambios.length){ alert('No hay nada que guardar.'); return; }

    /* Borrar un centro que ya estaba se avisa: casi siempre es sin querer. */
    const borra = cambios.filter(function(p){ return String(p.escrito || '').trim() === ''; }).length;
    if(borra && !confirm('Vas a dejar ' + borra + ' persona(s) sin centro de costo. ¿Seguir?')) return;

    const btn = document.getElementById('ccGuardar');
    btn.disabled = true;

    const datos = new FormData();
    datos.append('accion', 'guardar');
    datos.append('centros', JSON.stringify(cambios.map(function(p){
        return {correo: p.correo, centro_costo: String(p.escrito || '').trim(), nombre: p.nombre};
    })));

    fetch('centros_licencias_ms.php', {method: 'POST', body: datos, credentials: 'same-origin'})
        .then(function(r){ return r.json(); })
        .then(function(res){
            btn.disabled = false;
            if(!res.ok){ alert(res.error || 'No se pudo guardar.'); return; }
            ccPersonas.forEach(function(p){
                p.centro = String(p.escrito || '').trim();
                p.escrito = p.centro;
            });
            ccPintar();
            alert('Guardado: ' + res.puestos + ' centro(s) puesto(s)'
                + (res.borrados ? ', ' + res.borrados + ' borrado(s)' : '')
                + '.\nVuelve a bajar el Excel para verlos en la tabla por centro de costo.');
        })
        .catch(function(){
            btn.disabled = false;
            alert('No se pudo guardar.');
        });
}

function abrirModalLicencias(){
    const m = document.getElementById('modalLicencias');
    if(!m) return;
    m.classList.add('open');
    m.setAttribute('aria-hidden','false');
    const per = document.getElementById('licms_periodo');
    if(per && per.value === ''){
        /* La factura viene con un mes de desfase: en octubre se paga septiembre. */
        per.value = mesAnteriorLicencias(new Date().toISOString().slice(0, 7));
    }
}

/* "2026-10" -> "2026-09"; "2026-01" -> "2025-12". */
function mesAnteriorLicencias(ym){
    const m = /^(\d{4})-(\d{2})/.exec(String(ym || ''));
    if(!m) return '';
    let anio = Number(m[1]), mes = Number(m[2]) - 1;
    if(mes < 1){ mes = 12; anio--; }
    return anio + '-' + String(mes).padStart(2, '0');
}

function cerrarModalLicencias(){
    const m = document.getElementById('modalLicencias');
    if(!m) return;
    m.classList.remove('open');
    m.setAttribute('aria-hidden','true');
}

function limpiarFormularioLicencias(){
    const f = document.getElementById('formLicencias');
    if(f) f.reset();
    licEstado = {lineas: [], suscripciones: [], facturas: [], hash: '', sucursales: LIC_SUCURSALES, tipos: LIC_TIPOS};
    ['licms_lineas','licms_suscripciones','licms_facturas','licms_hash'].forEach(function(id){ setValCompra(id, ''); });
    ['licTablaMatriz','licTablaFacturas','licTablaProductos'].forEach(function(id){
        const t = document.querySelector('#' + id + ' tbody');
        if(t) t.innerHTML = '';
    });
    document.getElementById('licPendTipos').classList.add('oculto');
    document.getElementById('licPendSuc').classList.add('oculto');
    document.getElementById('licCajaProductos').classList.add('oculto');
    pintarProveedoresFacturaLic();
    document.getElementById('licHintUsuarios').textContent = 'Es el export de usuarios activos. De ahí sale quién tiene cada licencia; la sucursal se saca cruzando el correo contra el maestro de usuarios.';
    document.getElementById('licHintProductos').textContent = 'Sin este archivo el reparto igual funciona, pero la planilla no puede decir de qué proveedor es cada licencia.';
    bloqueoCamposLicencias(true);
    conciliarLicencias();
}

function bloqueoCamposLicencias(bloquear){
    const campos = document.getElementById('licCampos');
    const aviso  = document.getElementById('licAvisoBloqueo');
    const paso   = document.getElementById('licPasoUno');
    if(campos) campos.disabled = !!bloquear;
    if(aviso) aviso.classList.toggle('oculto', !bloquear);
    if(paso) paso.classList.toggle('listo', !bloquear);
}

function tipoLicPorId(id){
    return licEstado.tipos.find(function(t){ return String(t.id) === String(id); }) || null;
}

/* Cuántas licencias facturables tiene cada sucursal, por tipo. */
function contarLicencias(){
    const conteo = {};
    licEstado.lineas.forEach(function(l){
        const t = tipoLicPorId(l.tipo_id);
        if(!t || !t.facturable) return;
        const suc = String(l.sucursal || '').trim() || 'Sin sucursal';
        if(!conteo[suc]) conteo[suc] = {};
        conteo[suc][t.id] = (conteo[suc][t.id] || 0) + 1;
    });
    return conteo;
}

function tiposEnUsoLicencias(){
    const vistos = {};
    licEstado.lineas.forEach(function(l){
        const t = tipoLicPorId(l.tipo_id);
        if(t && t.facturable) vistos[t.id] = t;
    });
    return Object.values(vistos).sort(function(a,b){ return (a.orden||0) - (b.orden||0); });
}

function pintarMatrizLicencias(){
    const tabla = document.getElementById('licTablaMatriz');
    if(!tabla) return;
    const tipos = tiposEnUsoLicencias();
    const conteo = contarLicencias();

    tabla.querySelector('thead').innerHTML = '<tr><th>Sucursal</th>'
        + tipos.map(function(t){ return '<th style="width:96px">' + escaparStl(t.nombre) + '</th>'; }).join('')
        + '<th style="width:70px">Total</th></tr>';

    const sucursales = Object.keys(conteo).sort(function(a,b){
        const aSin = a === 'Sin sucursal' ? 1 : 0, bSin = b === 'Sin sucursal' ? 1 : 0;
        if(aSin !== bSin) return aSin - bSin;
        return a.localeCompare(b, 'es');
    });

    const totales = {};
    let granTotal = 0;
    let html = '';
    sucursales.forEach(function(suc){
        const sinAsignar = suc === 'Sin sucursal';
        let fila = 0;
        html += '<tr' + (sinAsignar ? ' style="color:#b91c1c"' : '') + '><td>' + escaparStl(suc) + '</td>';
        tipos.forEach(function(t){
            const n = conteo[suc][t.id] || 0;
            fila += n; totales[t.id] = (totales[t.id] || 0) + n;
            html += '<td>' + (n || '—') + '</td>';
        });
        granTotal += fila;
        html += '<td><b>' + fila + '</b></td></tr>';
    });
    html += '<tr class="stl-total"><td>Totales</td>'
          + tipos.map(function(t){ return '<td>' + (totales[t.id] || 0) + '</td>'; }).join('')
          + '<td>' + granTotal + '</td></tr>';
    tabla.querySelector('tbody').innerHTML = html;

    setValCompra('licms_lineas', JSON.stringify(licEstado.lineas));
}

/* Una fila de factura por proveedor y tipo. Las cantidades salen del CSV. */
function armarFacturasLicencias(){
    const conteo = contarLicencias();
    const porTipo = {};
    Object.keys(conteo).forEach(function(suc){
        Object.keys(conteo[suc]).forEach(function(tid){
            porTipo[tid] = (porTipo[tid] || 0) + conteo[suc][tid];
        });
    });

    /* Del CSV de productos se sabe qué proveedores ponen cada tipo. */
    const provPorTipo = {};
    licEstado.suscripciones.forEach(function(s){
        if(s.tipo_id === null || s.tipo_id === undefined) return;
        const nombre = String(s.proveedor || '').trim() || String(s.perfil || '').trim();
        if(nombre === '') return;
        if(!provPorTipo[s.tipo_id]) provPorTipo[s.tipo_id] = {};
        provPorTipo[s.tipo_id][nombre] = (provPorTipo[s.tipo_id][nombre] || 0) + (parseInt(s.compradas, 10) || 0);
    });

    /* Se conserva lo ya escrito para no borrarlo al recargar el otro CSV. */
    const escrito = {};
    licEstado.facturas.forEach(function(f){
        if(f.tipo_id === null || f.tipo_id === undefined) return;
        escrito[f.proveedor + '|' + f.tipo_id] = f;
    });
    const sueltos = licEstado.facturas.filter(function(f){ return f.tipo_id === null || f.tipo_id === undefined; });

    const nuevas = [];
    tiposEnUsoLicencias().forEach(function(t){
        const provs = provPorTipo[t.id] || {};
        const nombres = Object.keys(provs);
        const enUso = porTipo[t.id] || 0;

        if(!nombres.length){
            // Sin CSV de productos: una sola fila, sin proveedor conocido.
            const previa = escrito['|' + t.id] || {};
            nuevas.push({proveedor: '', tipo_id: t.id, tipo: t.nombre, factura_numero: previa.factura_numero || '',
                         factura_fecha: previa.factura_fecha || '', cantidad: enUso, valor_total: previa.valor_total || ''});
            return;
        }
        /* Se sugiere lo CONTRATADO a cada proveedor, no lo que esta en uso.

           Los proveedores facturan la suscripcion completa, tenga gente detras
           o no. La prueba esta en el PDF de Cloud SCP, que si declara sus
           cantidades: 20 Exchange, 6 Power BI Pro, 4 Power BI Premium y 20
           Microsoft 365 E3 — justo lo que le compramos, y no lo que se usa
           (Pro 15, Premium 6, E3 30). En la de Claro igual: 10 E3 por $336.420
           son $33.642 cada uno y 2 Premium por $47.376 son $23.688, numeros
           redondos solo al dividir por lo contratado.

           Ponerlo al revés no era un detalle: con "Office sin Teams" en 46 en
           vez de 126, la factura de $737.428 quedaba a $16.031 la licencia en
           vez de $5.853, y las 80 que se pagan sin usar —$468.208 al mes— no
           aparecian en ninguna parte del informe. */
        nombres.forEach(function(nombre){
            const previa = escrito[nombre + '|' + t.id] || {};
            nuevas.push({proveedor: nombre, tipo_id: t.id, tipo: t.nombre, factura_numero: previa.factura_numero || '',
                         factura_fecha: previa.factura_fecha || '',
                         cantidad: Math.max(0, parseInt(provs[nombre], 10) || 0),
                         valor_total: previa.valor_total || ''});
        });
    });

    licEstado.facturas = nuevas.concat(sueltos);
    pintarProveedoresFacturaLic();
}

function pintarFacturasLicencias(){
    const cuerpo = document.querySelector('#licTablaFacturas tbody');
    if(!cuerpo) return;
    const opcionesSuc = ['<option value="">— Sucursal —</option>'].concat(
        licEstado.sucursales.map(function(s){ return '<option value="' + escaparStl(s) + '">' + escaparStl(s) + '</option>'; })
    ).join('');

    cuerpo.innerHTML = licEstado.facturas.map(function(f, i){
        const suelto = (f.tipo_id === null || f.tipo_id === undefined);
        if(suelto){
            return '<tr>'
                + '<td><input class="form-control" type="text" value="' + escaparStl(f.proveedor || '') + '" placeholder="Proveedor" oninput="editarFacturaLic(' + i + ',\'proveedor\',this.value)"></td>'
                + '<td><input class="form-control" type="text" value="' + escaparStl(f.concepto || 'Consumo extra') + '" placeholder="Concepto" oninput="editarFacturaLic(' + i + ',\'concepto\',this.value)"></td>'
                + '<td><input class="form-control" type="text" value="' + escaparStl(f.factura_numero || '') + '" oninput="editarFacturaLic(' + i + ',\'factura_numero\',this.value)"></td>'
                + '<td><select class="form-control" onchange="editarFacturaLic(' + i + ',\'reparto\',this.value)">'
                +   '<option value="prorrata"' + (f.reparto === 'prorrata' ? ' selected' : '') + '>A prorrata de todo</option>'
                +   '<option value="tipo"' + (f.reparto === 'tipo' ? ' selected' : '') + '>Solo entre quienes tienen…</option>'
                +   '<option value="sucursal"' + (f.reparto === 'sucursal' ? ' selected' : '') + '>A una sucursal</option>'
                +   '<option value="aparte"' + (f.reparto === 'aparte' ? ' selected' : '') + '>Sin repartir</option>'
                + '</select></td>'
                + '<td>' + (f.reparto === 'tipo'
                    ? '<select class="form-control" onchange="editarFacturaLic(' + i + ',\'reparto_tipo_id\',this.value)">' + opcionesTipoLic(f.reparto_tipo_id) + '</select>'
                    : '<select class="form-control" onchange="editarFacturaLic(' + i + ',\'sucursal_fija\',this.value)"' + (f.reparto === 'sucursal' ? '' : ' disabled') + '>' + opcionesSuc + '</select>') + '</td>'
                + '<td><input class="form-control" type="text" inputmode="numeric" value="' + escaparStl(f.valor_total || '') + '" placeholder="$0" oninput="editarMontoLic(' + i + ',this)"></td>'
                + '</tr>';
        }
        return '<tr>'
            + '<td>' + escaparStl(f.proveedor || '—')
            +   ' <button type="button" class="item-quitar" title="Quitar esta línea" onclick="quitarFacturaLic(' + i + ')">&times;</button></td>'
            + '<td>' + escaparStl(f.tipo || '') + '</td>'
            + '<td><input class="form-control" type="text" value="' + escaparStl(f.factura_numero || '') + '" placeholder="N°" oninput="editarFacturaLic(' + i + ',\'factura_numero\',this.value)"></td>'
            + '<td><input class="form-control" type="date" value="' + escaparStl(f.factura_fecha || '') + '" onchange="editarFacturaLic(' + i + ',\'factura_fecha\',this.value)"></td>'
            + '<td><input class="form-control" type="number" min="0" value="' + (parseInt(f.cantidad, 10) || 0) + '" oninput="editarFacturaLic(' + i + ',\'cantidad\',this.value)"></td>'
            + '<td><input class="form-control" type="text" inputmode="numeric" value="' + escaparStl(f.valor_total || '') + '" placeholder="$0" oninput="editarMontoLic(' + i + ',this)"></td>'
            + '</tr>';
    }).join('');
}

/* El desplegable de proveedores para subir su detalle de factura. */
function pintarProveedoresFacturaLic(){
    const sel = document.getElementById('licFacturaProveedor');
    if(!sel) return;
    const vistos = {};
    licEstado.suscripciones.forEach(function(s){
        const n = String(s.proveedor || '').trim() || String(s.perfil || '').trim();
        if(n !== '') vistos[n] = true;
    });
    licEstado.facturas.forEach(function(f){ if(String(f.proveedor || '').trim() !== '') vistos[f.proveedor] = true; });
    /* Si el CSV de productos todavía no está, se ofrecen los proveedores que ya
       se conocen: así la factura se puede leer igual. */
    if(Object.keys(vistos).length === 0){
        (LIC_PROVEEDORES || []).forEach(function(n){ if(String(n).trim() !== '') vistos[n] = true; });
    }
    const nombres = Object.keys(vistos).sort();
    const actual = sel.value;
    sel.innerHTML = nombres.length
        ? nombres.map(function(n){ return '<option value="' + escaparStl(n) + '">' + escaparStl(n) + '</option>'; }).join('')
        : '<option value="">— Sin proveedores —</option>';
    if(actual && nombres.indexOf(actual) >= 0) sel.value = actual;
}

/* Saca una línea de la grilla. Hace falta sobre todo cuando se sube el
   archivo de un proveedor con el otro seleccionado y se cuela una fila. */
function quitarFacturaLic(i){
    if(!licEstado.facturas[i]) return;
    licEstado.facturas.splice(i, 1);
    pintarFacturasLicencias();
    pintarProveedoresFacturaLic();
    conciliarLicencias();
}

function editarFacturaLic(i, campo, valor){
    if(!licEstado.facturas[i]) return;
    licEstado.facturas[i][campo] = valor;
    if(campo === 'reparto') pintarFacturasLicencias();
    conciliarLicencias();
}

/* Mismo formato de plata que el monto de Starlink. */
function editarMontoLic(i, campo){
    const antes = campo.value;
    const corte = (campo.selectionStart === null) ? antes.length : campo.selectionStart;
    const digitosAntes = antes.slice(0, corte).replace(/\D/g, '').length;
    const digitos = antes.replace(/\D/g, '');
    campo.value = digitos === '' ? '' : '$' + milesCompra(digitos);

    let pos = campo.value.length;
    if(digitosAntes === 0){ pos = campo.value.length ? 1 : 0; }
    else {
        let vistos = 0;
        for(let k = 0; k < campo.value.length; k++){
            if(/\d/.test(campo.value[k])) vistos++;
            if(vistos === digitosAntes){ pos = k + 1; break; }
        }
    }
    try { campo.setSelectionRange(pos, pos); } catch(e){}

    if(licEstado.facturas[i]) licEstado.facturas[i].valor_total = campo.value;
    conciliarLicencias();
}

/* Tipos de licencia en uso, para los cargos que pertenecen a uno solo
   (el "Microsoft 365 E3 consumo" de Cloud SCP, por ejemplo). */
function opcionesTipoLic(elegido){
    return ['<option value="">— Elegir licencia —</option>'].concat(
        tiposEnUsoLicencias().map(function(t){
            return '<option value="' + t.id + '"' + (String(elegido) === String(t.id) ? ' selected' : '') + '>'
                 + escaparStl(t.nombre) + '</option>';
        })
    ).join('');
}

function agregarCargoLicencias(){
    licEstado.facturas.push({proveedor: '', tipo_id: null, concepto: 'Consumo extra', factura_numero: '',
                             factura_fecha: '', cantidad: 0, valor_total: '', reparto: 'prorrata',
                             sucursal_fija: '', reparto_tipo_id: ''});
    pintarFacturasLicencias();
    conciliarLicencias();
}

/* Licencias del catálogo que el CSV trajo con otro nombre. */
function pintarPendientesTiposLic(sinTipo){
    const caja = document.getElementById('licPendTipos');
    const lista = document.getElementById('licPendTiposLista');
    if(!caja || !lista) return;
    if(!sinTipo || !sinTipo.length){ caja.classList.add('oculto'); lista.innerHTML = ''; return; }

    const opciones = ['<option value="">— Elegir —</option>']
        .concat(licEstado.tipos.map(function(t){
            return '<option value="' + t.id + '">' + escaparStl(t.nombre) + (t.facturable ? '' : ' (no facturable)') + '</option>';
        }))
        .concat(['<option value="__gratis__">No facturable (ignorar)</option>']).join('');

    lista.innerHTML = sinTipo.map(function(p){
        return '<div class="stl-kit">'
             + '<div><b class="mono">' + escaparStl(p.licencia) + '</b>'
             + '<span class="muted" style="display:block;font-size:11px">' + p.usuarios + ' usuario(s)</span></div>'
             + '<select class="form-control" data-lic="' + escaparStl(p.licencia) + '" onchange="asignarTipoLic(this)">' + opciones + '</select>'
             + '</div>';
    }).join('');
    caja.classList.remove('oculto');
}

function asignarTipoLic(select){
    const licencia = select.getAttribute('data-lic') || '';
    const valor = select.value;
    licEstado.lineas.forEach(function(l){
        if(String(l.licencia_cruda || '') !== licencia) return;
        l.tipo_id = (valor === '' || valor === '__gratis__') ? null : parseInt(valor, 10);
        l.ignorar = (valor === '__gratis__');
    });
    pintarMatrizLicencias();
    armarFacturasLicencias();
    pintarFacturasLicencias();
    conciliarLicencias();
}

/* Usuarios que no están en el maestro o no tienen sucursal. */
function pintarPendientesSucLic(sinSucursal){
    const caja = document.getElementById('licPendSuc');
    const lista = document.getElementById('licPendSucLista');
    if(!caja || !lista) return;
    if(!sinSucursal || !sinSucursal.length){ caja.classList.add('oculto'); lista.innerHTML = ''; return; }

    /* El desplegable de "poner a todos" usa las mismas sucursales conocidas. */
    const masiva = document.getElementById('licSucursalMasiva');
    if(masiva){
        masiva.innerHTML = ['<option value="">— Elegir sucursal —</option>']
            .concat(licEstado.sucursales.map(function(s){ return '<option value="' + escaparStl(s) + '">' + escaparStl(s) + '</option>'; }))
            .join('');
    }
    const sugerencias = licEstado.sucursales.map(function(s){ return '<option value="' + escaparStl(s) + '"></option>'; }).join('');
    lista.innerHTML = '<datalist id="licSucursalesVistas">' + sugerencias + '</datalist>'
        + sinSucursal.map(function(p){
            return '<div class="stl-kit">'
                 + '<div><b class="mono">' + escaparStl(p.upn) + '</b>'
                 + '<span class="muted" style="display:block;font-size:11px">' + escaparStl(String(p.nombre || '').slice(0, 60)) + '</span></div>'
                 + '<input class="form-control" type="text" list="licSucursalesVistas" placeholder="Escribe la sucursal"'
                 + ' data-upn="' + escaparStl(p.upn) + '" oninput="asignarSucursalLic(this)">'
                 + '</div>';
        }).join('');
    caja.classList.remove('oculto');
}

/* Rellena de una sola vez todos los que quedaron sin sucursal. */
function asignarTodasSucursalLic(){
    const sel = document.getElementById('licSucursalMasiva');
    const suc = sel ? String(sel.value || '').trim() : '';
    if(suc === '') return;
    document.querySelectorAll('#licPendSucLista input[data-upn]').forEach(function(inp){
        if(String(inp.value || '').trim() !== '') return;   // no pisa lo ya escrito
        inp.value = suc;
        const upn = inp.getAttribute('data-upn') || '';
        licEstado.lineas.forEach(function(l){ if(String(l.upn || '') === upn) l.sucursal = suc; });
    });
    pintarMatrizLicencias();
    conciliarLicencias();
}

function asignarSucursalLic(campo){
    const upn = campo.getAttribute('data-upn') || '';
    const suc = String(campo.value || '').trim();
    licEstado.lineas.forEach(function(l){ if(String(l.upn || '') === upn) l.sucursal = suc; });
    pintarMatrizLicencias();
    conciliarLicencias();
}

function pintarProductosLicencias(porTipo){
    const caja = document.getElementById('licCajaProductos');
    const cuerpo = document.querySelector('#licTablaProductos tbody');
    if(!caja || !cuerpo) return;
    if(!porTipo || !porTipo.length){ caja.classList.add('oculto'); cuerpo.innerHTML = ''; return; }

    cuerpo.innerHTML = porTipo.map(function(t){
        const provs = (t.proveedores || []).map(function(p){ return escaparStl(p.proveedor) + ' (' + p.compradas + ')'; }).join(' · ');
        return '<tr><td>' + escaparStl(t.tipo) + '</td><td>' + t.asignadas + '</td><td>' + (provs || '—') + '</td></tr>';
    }).join('');
    caja.classList.remove('oculto');
}

/* Lo repartido contra lo facturado. */
function conciliarLicencias(){
    const franja = document.getElementById('licConciliacion');
    const texto  = document.getElementById('licConcTexto');
    const boton  = document.getElementById('licBtnGuardar');
    if(!franja || !texto || !boton) return;

    let facturado = 0;
    licEstado.facturas.forEach(function(f){
        const suelto = (f.tipo_id === null || f.tipo_id === undefined);
        if(suelto && f.reparto === 'aparte') return;
        facturado += parseInt(String(f.valor_total || '').replace(/\D/g, ''), 10) || 0;
    });
    /* El reparto no pierde pesos, así que lo repartido es lo facturado menos
       lo que quede sin sucursal donde cargarse. */
    const repartido = facturado;

    const faltanSuc = licEstado.lineas.filter(function(l){
        const t = tipoLicPorId(l.tipo_id);
        return t && t.facturable && String(l.sucursal || '').trim() === '';
    }).length;
    const faltanTipo = licEstado.lineas.filter(function(l){
        return (l.tipo_id === null || l.tipo_id === undefined) && !l.ignorar;
    }).length;

    document.getElementById('licTotalRepartido').textContent = pesosStl(repartido);
    document.getElementById('licTotalFacturado').textContent = facturado > 0 ? pesosStl(facturado) : '—';
    document.getElementById('licDiferencia').textContent = facturado > 0 ? pesosStl(Math.abs(repartido - facturado)) : '—';

    franja.classList.remove('ok','mal');
    let puedeGuardar = licEstado.lineas.length > 0;

    if(!licEstado.lineas.length){
        texto.innerHTML = '<i class="fas fa-circle-info"></i> Sube el CSV de usuarios para empezar.';
    } else if(faltanTipo > 0){
        franja.classList.add('mal');
        texto.innerHTML = '<i class="fas fa-triangle-exclamation"></i> Hay ' + faltanTipo
                        + ' licencia(s) que no están en el catálogo. Dile a qué corresponden antes de guardar.';
        puedeGuardar = false;
    } else if(faltanSuc > 0){
        franja.classList.add('mal');
        texto.innerHTML = '<i class="fas fa-triangle-exclamation"></i> Quedan ' + faltanSuc
                        + ' licencia(s) sin sucursal. El desglose por sucursal es justamente lo que se quiere: complétalas antes de guardar.';
        puedeGuardar = false;
    } else if(!licEstado.suscripciones.length){
        franja.classList.add('mal');
        texto.innerHTML = '<i class="fas fa-triangle-exclamation"></i> Falta el CSV de productos del paso 2: sin él no se sabe de qué proveedor es cada licencia'
                        + (facturado > 0 ? ' y no se pueden usar los precios de cada factura.' : '.');
    } else if(facturado <= 0){
        texto.innerHTML = '<i class="fas fa-circle-info"></i> Listo el conteo por sucursal. Sube el detalle de cada proveedor —o escribe los montos— para repartir la plata.';
    } else {
        franja.classList.add('ok');
        const mixtos = licEstado.facturas.filter(function(f){ return f.tipo_id !== null && f.tipo_id !== undefined; })
            .reduce(function(acc, f){ acc[f.tipo_id] = (acc[f.tipo_id] || 0) + 1; return acc; }, {});
        const cuantosMixtos = Object.keys(mixtos).filter(function(k){ return mixtos[k] > 1; }).length;
        texto.innerHTML = '<i class="fas fa-circle-check"></i> El reparto cuadra con lo facturado.'
            + (cuantosMixtos > 0 ? ' En ' + cuantosMixtos + ' tipo(s) que venden los dos proveedores, las licencias de cada sucursal se reparten respetando las cantidades de cada factura.' : '');
    }

    setValCompra('licms_lineas', JSON.stringify(licEstado.lineas));
    setValCompra('licms_suscripciones', JSON.stringify(licEstado.suscripciones));
    setValCompra('licms_facturas', JSON.stringify(licEstado.facturas));
    boton.disabled = !puedeGuardar;
}

/* Paso 1: el CSV de usuarios. */
/* =========================================================
   TODOS LOS ARCHIVOS DEL MES, DE UNA VEZ

   Se sueltan juntos y el sistema los reparte. El orden en que se procesan no es
   el orden en que llegaron: primero el CSV de usuarios, despues el de productos
   y al final las facturas. Tiene que ser asi porque las filas de la factura se
   cuelgan de los tipos de licencia que arma el CSV de usuarios, y de que
   proveedor es cada una lo dice el de productos.

   Las dos partes de la factura de Claro se juntan solas: el PDF trae el numero,
   la fecha y el total, pero ninguna linea de detalle; el Excel trae las lineas
   sin fecha. Se cruzan por el numero de factura y se comprueba que el detalle
   sume lo que dice el documento.
   ========================================================= */

/* Meter un archivo en un <input type=file> de verdad, para que se suba con el
   formulario y quede guardado junto al mes. */
function licPonerEnInput(idInput, archivo){
    const input = document.getElementById(idInput);
    if(!input || !archivo || typeof DataTransfer === 'undefined') return false;
    try {
        const dt = new DataTransfer();
        dt.items.add(archivo);
        input.files = dt.files;
        return true;
    } catch(e){
        return false;   /* navegador viejo: se sube por el paso de abajo */
    }
}

function licSoltarFila(nombre, etiqueta, detalle, estado){
    const cuerpo = document.querySelector('#licSoltarTabla tbody');
    const tr = document.createElement('tr');
    const clase = estado === 'bien' ? 'bien' : (estado === 'fuera' ? 'fuera' : 'ojo');
    tr.innerHTML = '<td>' + escaparStl(nombre) + '</td>'
                 + '<td><span class="lic-soltar-est ' + clase + '">' + escaparStl(etiqueta) + '</span></td>'
                 + '<td>' + escaparStl(detalle) + '</td>';
    cuerpo.appendChild(tr);
    return tr;
}

function licSoltarProcesar(lista){
    const archivos = Array.prototype.slice.call(lista || []);
    if(!archivos.length) return;

    const caja = document.getElementById('licSoltarCaja');
    const aviso = document.getElementById('licSoltarAviso');
    document.querySelector('#licSoltarTabla tbody').innerHTML = '';
    caja.classList.remove('oculto');
    aviso.classList.remove('oculto');
    aviso.textContent = 'Reconociendo ' + archivos.length + ' archivo(s)...';

    /* Paso A: preguntar por cada uno que es. */
    const preguntas = archivos.map(function(archivo){
        const envio = new FormData();
        envio.append('archivo', archivo);
        envio.append('tipo', 'auto');
        return fetch('analizar_licencias_ms.php', {method:'POST', body:envio, cache:'no-store'})
            .then(function(r){ return r.json(); })
            .then(function(res){ return {archivo: archivo, res: res || {}}; })
            .catch(function(){ return {archivo: archivo, res: {ok:false, error:'No se pudo leer.'}}; });
    });

    Promise.all(preguntas).then(function(vistos){
        const etiquetas = {
            usuarios:  'CSV de usuarios',
            productos: 'CSV de productos',
            factura:   'Factura',
            centros:   'Centros de costo',
            export:    'Lo generó el sistema'
        };
        const utiles = {usuarios: null, productos: null, facturas: [], centros: null};
        const problemas = [];

        vistos.forEach(function(v){
            const nombre = v.archivo.name;
            if(!v.res.ok){
                licSoltarFila(nombre, 'No se pudo leer', v.res.error || '', 'ojo');
                problemas.push(nombre);
                return;
            }
            const que = String(v.res.que || '');
            if(que === ''){
                licSoltarFila(nombre, 'No se reconoce', 'Columnas: ' + (v.res.encabezados || []).join(', '), 'ojo');
                problemas.push(nombre);
                return;
            }
            if(que === 'export'){
                licSoltarFila(nombre, etiquetas.export, v.res.resumen || '', 'fuera');
                return;
            }
            /* De cada clase se usa uno solo; si vienen dos, gana el primero. */
            if(que === 'usuarios' || que === 'productos' || que === 'centros'){
                if(utiles[que]){
                    licSoltarFila(nombre, etiquetas[que], 'ya venía otro igual: este se deja fuera', 'fuera');
                    return;
                }
                utiles[que] = {archivo: v.archivo, res: v.res};
            } else if(que === 'factura'){
                utiles.facturas.push({archivo: v.archivo, res: v.res});
            }
            v.fila = licSoltarFila(nombre, etiquetas[que] || que, v.res.resumen || '', 'bien');
        });

        /* Paso B: juntar las facturas por proveedor. El PDF y el Excel de Claro
           son la misma factura partida en dos. */
        const porProveedor = {};
        utiles.facturas.forEach(function(f){
            const d = f.res.factura || {};
            const prov = String(d.proveedor || '').trim() || 'sin reconocer';
            if(!porProveedor[prov]) porProveedor[prov] = {detalle:null, numero:'', fecha:'', declarado:0, archivos:[]};
            const g = porProveedor[prov];
            g.archivos.push(f.archivo.name);
            if((parseInt(d.lineas,10)||0) > 0 && !g.detalle) g.detalle = f;
            if(!g.numero && d.numero) g.numero = String(d.numero);
            if(!g.fecha && d.fecha) g.fecha = String(d.fecha);
            if((Number(d.total_declarado)||0) > g.declarado) g.declarado = Number(d.total_declarado)||0;
        });

        /* Paso C: procesarlos en orden. */
        let cadena = Promise.resolve();
        const hechos = [];

        if(utiles.usuarios){
            cadena = cadena.then(function(){
                licPonerEnInput('licms_archivo_usuarios', utiles.usuarios.archivo);
                return licLeerUsuarios(utiles.usuarios.archivo);
            }).then(function(){ hechos.push('usuarios'); });
        }
        if(utiles.productos){
            cadena = cadena.then(function(){
                licPonerEnInput('licms_archivo_productos', utiles.productos.archivo);
                return licLeerProductos(utiles.productos.archivo);
            }).then(function(){ hechos.push('productos'); });
        }

        const notas = [];
        Object.keys(porProveedor).forEach(function(prov){
            const g = porProveedor[prov];
            if(!g.detalle){
                notas.push('De ' + prov + ' llegó la factura' + (g.numero ? ' N° ' + g.numero : '')
                    + ' pero sin el detalle por producto. Falta el archivo del desglose: sin él no se sabe cuánto es de cada licencia.');
                return;
            }
            cadena = cadena.then(function(){
                return licLeerFactura(g.detalle.archivo, prov === 'sin reconocer' ? '' : prov);
            }).then(function(){
                /* El numero y la fecha pueden venir del otro archivo del mismo
                   proveedor: se completan las filas que quedaron en blanco. */
                licEstado.facturas.forEach(function(fila){
                    if(fila.proveedor !== prov) return;
                    if(!fila.factura_numero && g.numero) fila.factura_numero = g.numero;
                    if(!fila.factura_fecha && g.fecha) fila.factura_fecha = g.fecha;
                });
                pintarFacturasLicencias();
                conciliarLicencias();

                /* Que el detalle sume lo que dice el documento. */
                const suma = Number((g.detalle.res.factura || {}).total_lineas) || 0;
                if(g.declarado > 0 && suma > 0){
                    notas.push(Math.abs(suma - g.declarado) <= 2
                        ? prov + ': el desglose suma ' + pesosStl(suma) + ' y la factura dice lo mismo — cuadra.'
                        : prov + ': OJO, el desglose suma ' + pesosStl(suma) + ' pero la factura dice '
                          + pesosStl(g.declarado) + '. Revísalo antes de guardar.');
                }
                hechos.push('factura de ' + prov);
            });
        });

        if(utiles.centros){
            cadena = cadena.then(function(){
                const filas = utiles.centros.res.centros || [];
                setValCompra('licms_centros', JSON.stringify(filas));
                if(filas.length) hechos.push(filas.length + ' centros de costo');
                else notas.push('La planilla de centros de costo no se pudo usar: no se encontró la columna del correo o la del centro.');
            });
        }

        /* Paso D: el mes que se paga, sacado de la fecha de la factura: un mes
           antes, porque la de octubre paga septiembre. Si se eligió a mano, se respeta. */
        cadena = cadena.then(function(){
            const campoPer = document.getElementById('licms_periodo');
            if(campoPer && campoPer.dataset.tocado !== '1'){
                let fecha = '';
                Object.keys(porProveedor).forEach(function(p){ if(!fecha && porProveedor[p].fecha) fecha = porProveedor[p].fecha; });
                if(/^\d{4}-\d{2}/.test(fecha)) campoPer.value = mesAnteriorLicencias(fecha.slice(0, 7));
            }
        });

        cadena.then(function(){
            const partes = [];
            if(hechos.length) partes.push('Cargado: ' + hechos.join(', ') + '.');
            if(!utiles.usuarios) partes.push('Falta el CSV de usuarios: sin él no se puede guardar el mes.');
            if(!utiles.productos) partes.push('Falta el CSV de productos: sin él no se sabe de qué proveedor es cada licencia.');
            if(problemas.length) partes.push('No se pudo con: ' + problemas.join(', ') + '.');
            aviso.textContent = partes.concat(notas).join('  ');
        });
    });
}

/* El recuadro: se puede arrastrar encima o apretar el boton. */
(function(){
    const zona = document.getElementById('licSoltar');
    const input = document.getElementById('licSoltarInput');
    if(!zona || !input) return;

    input.addEventListener('change', function(){
        licSoltarProcesar(this.files);
        this.value = '';   /* para poder volver a soltar los mismos */
    });

    ['dragenter','dragover'].forEach(function(ev){
        zona.addEventListener(ev, function(e){ e.preventDefault(); zona.classList.add('encima'); });
    });
    ['dragleave','drop'].forEach(function(ev){
        zona.addEventListener(ev, function(e){ e.preventDefault(); zona.classList.remove('encima'); });
    });
    zona.addEventListener('drop', function(e){
        if(e.dataTransfer && e.dataTransfer.files) licSoltarProcesar(e.dataTransfer.files);
    });
})();
/* Devuelve una promesa para poder encadenarla con los otros pasos. */
function licLeerUsuarios(archivo){
        const hint = document.getElementById('licHintUsuarios');
        if(!archivo){
            licEstado.lineas = [];
            bloqueoCamposLicencias(true);
            conciliarLicencias();
            return Promise.resolve();
        }
        hint.textContent = 'Leyendo el CSV de usuarios...';
        const envio = new FormData();
        envio.append('archivo', archivo);
        envio.append('tipo', 'usuarios');

        return fetch('analizar_licencias_ms.php', {method: 'POST', body: envio, cache: 'no-store'})
            .then(function(r){ return r.json(); })
            .then(function(res){
                if(!res || !res.ok){
                    hint.textContent = (res && res.error) ? res.error : 'No se pudo leer el CSV.';
                    licEstado.lineas = [];
                    bloqueoCamposLicencias(true);
                    conciliarLicencias();
                    return;
                }
                if(res.ya_importado){
                    hint.textContent = 'Este mismo CSV ya está importado (período ' + (res.ya_importado.periodo || '?') + '). Sube otro.';
                    licEstado.lineas = [];
                    bloqueoCamposLicencias(true);
                    conciliarLicencias();
                    return;
                }

                licEstado.lineas = res.lineas || [];
                licEstado.hash = res.hash || '';
                if(res.tipos && res.tipos.length) licEstado.tipos = res.tipos;
                if(res.sucursales && res.sucursales.length) licEstado.sucursales = res.sucursales;
                setValCompra('licms_hash', licEstado.hash);

                bloqueoCamposLicencias(false);
                pintarPendientesTiposLic(res.sin_tipo || []);
                pintarPendientesSucLic(res.sin_sucursal || []);
                pintarMatrizLicencias();
                armarFacturasLicencias();
                pintarFacturasLicencias();
                conciliarLicencias();

                hint.textContent = res.usuarios + ' usuario(s) leídos · ' + licEstado.lineas.length + ' licencia(s) asignadas'
                    + ((res.sin_sucursal || []).length ? ' · ' + res.sin_sucursal.length + ' sin sucursal' : '') + '.';
            })
            .catch(function(){
                hint.textContent = 'No se pudo analizar el CSV. Revisa que sea el export de usuarios del tenant.';
                licEstado.lineas = [];
                bloqueoCamposLicencias(true);
                conciliarLicencias();
            });
}
const licInputUsuarios = document.getElementById('licms_archivo_usuarios');
if(licInputUsuarios){
    licInputUsuarios.addEventListener('change', function(){
        licLeerUsuarios(this.files && this.files[0]);
    });
}

/* Paso 2: el CSV de productos, que dice quién vende qué. */
function licLeerProductos(archivo){
        const hint = document.getElementById('licHintProductos');
        if(!archivo) return Promise.resolve();

        hint.textContent = 'Leyendo el CSV de productos...';
        const envio = new FormData();
        envio.append('archivo', archivo);
        envio.append('tipo', 'productos');

        return fetch('analizar_licencias_ms.php', {method: 'POST', body: envio, cache: 'no-store'})
            .then(function(r){ return r.json(); })
            .then(function(res){
                if(!res || !res.ok){
                    hint.textContent = (res && res.error) ? res.error : 'No se pudo leer el CSV de productos.';
                    return;
                }
                licEstado.suscripciones = res.suscripciones || [];
                pintarProductosLicencias(res.por_tipo || []);
                armarFacturasLicencias();
                pintarFacturasLicencias();
                conciliarLicencias();

                const sinNombre = (res.perfiles || []).filter(function(p){ return !p.proveedor; });
                hint.textContent = licEstado.suscripciones.length + ' suscripción(es) leídas'
                    + (sinNombre.length ? ' · ' + sinNombre.length + ' perfil(es) de facturación sin nombre de proveedor' : '') + '.';
            })
            .catch(function(){
                hint.textContent = 'No se pudo analizar el CSV de productos.';
            });
}
const licInputProductos = document.getElementById('licms_archivo_productos');
if(licInputProductos){
    licInputProductos.addEventListener('change', function(){
        licLeerProductos(this.files && this.files[0]);
    });
}

/* Paso 4: el detalle que manda el proveedor, para no escribir los montos. */
/* El segundo argumento sirve para el recuadro de arriba: cuando ya se sabe de
   quien es la factura —porque lo dijo su PDF— no hay que volver a adivinarlo. */
function licLeerFactura(archivo, proveedorSabido){
        const hint = document.getElementById('licHintFacturas');
        if(!archivo) return Promise.resolve();
        /* Ya no se exige elegirlo antes: si viene en blanco, el propio documento
           dice de quién es (por el RUT o el nombre del emisor) y queda elegido. */
        let proveedor = String(proveedorSabido || '').trim()
                     || (document.getElementById('licFacturaProveedor') || {}).value || '';

        hint.textContent = proveedor !== '' ? 'Leyendo el detalle de ' + proveedor + '...' : 'Leyendo la factura...';
        const envio = new FormData();
        envio.append('archivo', archivo);
        envio.append('tipo', 'factura');
        envio.append('proveedor', proveedor);

        return fetch('analizar_licencias_ms.php', {method: 'POST', body: envio, cache: 'no-store'})
            .then(function(r){ return r.json(); })
            .then(function(res){
                if(!res || !res.ok){
                    hint.textContent = (res && res.error) ? res.error : 'No se pudo leer el detalle del proveedor.';
                    return;
                }

                /* El proveedor que reconoció el documento: se deja elegido en el
                   desplegable para que las filas se le carguen a él. */
                if(String(res.proveedor || '').trim() !== ''){
                    proveedor = String(res.proveedor).trim();
                    const selProv = document.getElementById('licFacturaProveedor');
                    if(selProv){
                        if(!Array.prototype.some.call(selProv.options, function(o){ return o.value === proveedor; })){
                            const op = document.createElement('option');
                            op.value = proveedor; op.textContent = proveedor;
                            selProv.appendChild(op);
                        }
                        selProv.value = proveedor;
                    }
                }
                if(proveedor === ''){
                    hint.textContent = 'No se pudo saber de qué proveedor es la factura. Elígelo en la lista y vuelve a subirla.';
                    return;
                }
                /* Qué vende cada proveedor según el CSV de productos: sirve para
                   avisar si el archivo no corresponde al proveedor elegido. */
                const vendePorProveedor = {};
                licEstado.suscripciones.forEach(function(s){
                    const n = String(s.proveedor || '').trim() || String(s.perfil || '').trim();
                    if(n === '' || s.tipo_id === null || s.tipo_id === undefined) return;
                    vendePorProveedor[n + '|' + s.tipo_id] = true;
                });
                const hayProductos = licEstado.suscripciones.length > 0;

                let puestas = 0;
                const ajenas = [];
                (res.lineas || []).forEach(function(l){
                    const fila = licEstado.facturas.find(function(f){
                        return String(f.tipo_id) === String(l.tipo_id) && f.proveedor === proveedor;
                    });
                    const monto = '$' + milesCompra(String(Math.round(Number(l.valor_total) || 0)));
                    if(fila){
                        fila.valor_total = monto;
                        if(l.factura_numero) fila.factura_numero = l.factura_numero;
                        if(res.factura_fecha && !fila.factura_fecha) fila.factura_fecha = res.factura_fecha;
                        puestas++;
                        return;
                    }
                    /* Si el tenant dice que este proveedor no vende esa licencia,
                       lo más probable es que el archivo sea del otro. No se
                       inventa la fila: se avisa. */
                    if(hayProductos && !vendePorProveedor[proveedor + '|' + l.tipo_id]){
                        ajenas.push(l.tipo);
                        return;
                    }
                    licEstado.facturas.push({proveedor: proveedor, tipo_id: l.tipo_id, tipo: l.tipo,
                        factura_numero: l.factura_numero || '', factura_fecha: '',
                        cantidad: parseInt(l.cantidad, 10) || 0, valor_total: monto});
                    puestas++;
                });
                pintarFacturasLicencias();
                pintarProveedoresFacturaLic();
                conciliarLicencias();

                const partes = [puestas + ' línea(s) cargadas en ' + proveedor];
                if(ajenas.length){
                    partes.push('OJO: ' + ajenas.join(', ') + ' no la vende ' + proveedor
                        + ' según el CSV de productos — ¿este archivo es del otro proveedor? No se cargaron');
                }
                if((res.ignoradas || []).length){
                    partes.push((res.ignoradas.length) + ' línea(s) del archivo no son licencias y se dejaron fuera ('
                        + pesosStl(res.total_otros) + ': ' + res.ignoradas.slice(0, 3).map(function(i){ return i.producto; }).join(', ')
                        + (res.ignoradas.length > 3 ? '…' : '') + ')');
                }
                hint.textContent = partes.join('. ') + '.';
            })
            .catch(function(){
                hint.textContent = 'No se pudo leer el archivo. Escribe los montos a mano.';
            });
}
const licInputFactura = document.getElementById('licArchivoFactura');
if(licInputFactura){
    licInputFactura.addEventListener('change', function(){
        licLeerFactura(this.files && this.files[0], '');
    });
}

/* ==========================================================
   SECCIONES CREADAS DESDE LA PÁGINA
   ========================================================== */
function abrirModalSeccion(){
    const m = document.getElementById('modalSeccion');
    if(!m) return;
    m.classList.add('open');
    m.setAttribute('aria-hidden','false');
    actualizarVistaPreviaSeccion();
}
function cerrarModalSeccion(){
    const m = document.getElementById('modalSeccion');
    if(!m) return;
    m.classList.remove('open');
    m.setAttribute('aria-hidden','true');
}

/* Se ve cómo va a quedar la pestaña antes de crearla. */
function actualizarVistaPreviaSeccion(){
    const previa = document.getElementById('secVistaPrevia');
    if(!previa) return;
    const titulo = String((document.getElementById('sec_titulo') || {}).value || '').trim() || 'Nombre de la sección';
    const icono = String((document.getElementById('sec_icono') || {}).value || 'fa-folder');
    previa.innerHTML = '<i class="fas ' + escaparStl(icono) + '"></i> ' + escaparStl(titulo) + ' <b>0</b>';
}
['sec_titulo','sec_icono'].forEach(function(id){
    const el = document.getElementById(id);
    if(el){ el.addEventListener('input', actualizarVistaPreviaSeccion); el.addEventListener('change', actualizarVistaPreviaSeccion); }
});

function abrirModalFacturaSeccion(seccionId, titulo){
    const m = document.getElementById('modalFacturaSeccion');
    if(!m) return;
    setValCompra('sec_id', seccionId);
    const t = document.getElementById('secFacturaTitulo');
    if(t) t.textContent = 'Nueva factura · ' + titulo;
    const per = document.getElementById('sec_periodo');
    if(per && per.value === ''){
        const hoy = new Date();
        per.value = hoy.getFullYear() + '-' + String(hoy.getMonth() + 1).padStart(2, '0');
    }
    m.classList.add('open');
    m.setAttribute('aria-hidden','false');
    recalcularSeccion();
}
function cerrarModalFacturaSeccion(){
    const m = document.getElementById('modalFacturaSeccion');
    if(!m) return;
    m.classList.remove('open');
    m.setAttribute('aria-hidden','true');
}

function limpiarFacturaSeccion(){
    const f = document.getElementById('formFacturaSeccion');
    const id = (document.getElementById('sec_id') || {}).value;
    if(f) f.reset();
    setValCompra('sec_id', id);   // el reset no debe perder de qué sección es
    recalcularSeccion();
}

/* Mismo formato de plata que el resto de la página. */
function formatearMontoSeccion(campo){
    const antes = campo.value;
    const corte = (campo.selectionStart === null) ? antes.length : campo.selectionStart;
    const digitosAntes = antes.slice(0, corte).replace(/\D/g, '').length;
    const digitos = antes.replace(/\D/g, '');
    campo.value = digitos === '' ? '' : '$' + milesCompra(digitos);

    let pos = campo.value.length;
    if(digitosAntes === 0){ pos = campo.value.length ? 1 : 0; }
    else {
        let vistos = 0;
        for(let i = 0; i < campo.value.length; i++){
            if(/\d/.test(campo.value[i])) vistos++;
            if(vistos === digitosAntes){ pos = i + 1; break; }
        }
    }
    try { campo.setSelectionRange(pos, pos); } catch(e){}
}

/* Lo repartido contra el total de la factura. */
function recalcularSeccion(){
    const franja = document.getElementById('secConciliacion');
    const texto = document.getElementById('secConcTexto');
    const boton = document.getElementById('secBtnGuardar');
    if(!franja || !texto) return;

    const soloDigitos = function(v){ return parseInt(String(v || '').replace(/\D/g, ''), 10) || 0; };
    const total = soloDigitos((document.getElementById('sec_monto') || {}).value);
    let repartido = 0;
    let cuantas = 0;
    document.querySelectorAll('.sec-monto-fila').forEach(function(inp){
        const v = soloDigitos(inp.value);
        if(v > 0){ repartido += v; cuantas++; }
    });
    const falta = total - repartido;

    document.getElementById('secTotalFactura').textContent = pesosStl(total);
    document.getElementById('secTotalRepartido').textContent = pesosStl(repartido);
    document.getElementById('secFalta').textContent = pesosStl(Math.abs(falta));

    franja.classList.remove('ok','mal');
    if(total <= 0){
        texto.innerHTML = '<i class="fas fa-circle-info"></i> Escribe el monto total de la factura y repártelo entre las sucursales.';
    } else if(repartido === 0){
        texto.innerHTML = '<i class="fas fa-circle-info"></i> Falta repartir los ' + pesosStl(total) + ' entre las sucursales.';
    } else if(falta === 0){
        franja.classList.add('ok');
        texto.innerHTML = '<i class="fas fa-circle-check"></i> Cuadra: los ' + pesosStl(total) + ' quedaron repartidos en ' + cuantas + ' sucursal(es).';
    } else if(falta > 0){
        franja.classList.add('mal');
        texto.innerHTML = '<i class="fas fa-triangle-exclamation"></i> Faltan ' + pesosStl(falta) + ' por repartir. Se puede guardar igual, queda marcado para revisar.';
    } else {
        franja.classList.add('mal');
        texto.innerHTML = '<i class="fas fa-triangle-exclamation"></i> Repartiste ' + pesosStl(-falta) + ' de más que el total de la factura.';
    }
    if(boton) boton.disabled = (total <= 0);
}

/* Abre y cierra el reparto de una factura guardada. */
function verDetalleSeccion(id){
    const fila = document.getElementById('secDetalle' + id);
    if(!fila) return;
    fila.style.display = (fila.style.display === 'none' || fila.style.display === '') ? 'table-row' : 'none';
}

['modalCompra','modalOc','modalStarlink','modalLicencias','modalSeccion','modalFacturaSeccion'].forEach(function(idModal){
    const m = document.getElementById(idModal);
    if(m){
        m.addEventListener('click', function(ev){
            if(ev.target === m){ m.classList.remove('open'); m.setAttribute('aria-hidden','true'); }
        });
    }
});

/* =========================================================
   AGREGAR UNA FACTURA A UN MES YA GUARDADO

   Se elige el archivo, lo lee el mismo analizador que usa la carga del mes
   (analizar_licencias_ms.php), se muestra lo que reconoció para revisarlo, y al
   guardar se le suman las líneas al mes. El desglose se recalcula solo.
   ========================================================= */
function abrirAgregarFacturaLic(idPeriodo, periodo){
    const caja = document.getElementById('modalAgregarFacturaLic');
    if(!caja) return;

    document.getElementById('fcLicPeriodoId').value = idPeriodo;
    document.getElementById('subAgregarFacturaLic').textContent =
        'Mes ' + periodo + ' — para cuando la factura del otro proveedor llega después.';

    /* Todo en blanco: la ventana se reusa para cualquier mes. */
    document.getElementById('fcLicArchivo').value = '';
    document.getElementById('fcLicLineas').value = '[]';
    document.getElementById('fcLicProveedor').value = '';
    document.getElementById('fcLicNumero').value = '';
    document.getElementById('fcLicFecha').value = '';
    document.getElementById('fcLicResumen').style.display = 'none';
    document.getElementById('fcLicFilas').innerHTML = '';
    document.getElementById('fcLicTotales').textContent = '';
    document.getElementById('fcLicGuardar').disabled = true;
    document.getElementById('fcLicHint').textContent = 'El sistema reconoce solo de quién es, su número y su fecha.';

    caja.classList.add('open');
    caja.setAttribute('aria-hidden', 'false');
}

function cerrarAgregarFacturaLic(){
    const caja = document.getElementById('modalAgregarFacturaLic');
    if(!caja) return;
    caja.classList.remove('open');
    caja.setAttribute('aria-hidden', 'true');
}

/* =========================================================
   EL CSV DE PRODUCTOS DE UN MES YA GUARDADO

   Lo lee el mismo analizador que la carga del mes (tipo=productos), se muestra
   lo que reconocio para revisarlo, y al guardar reemplaza las suscripciones de
   ese mes. Sin este archivo el reparto no sabe cuantas licencias compro cada
   proveedor: si la factura tampoco trae la cantidad —la de Claro no la trae—
   la plata de las licencias que nadie usa se le carga a quien si las usa.
   ========================================================= */
function abrirAgregarProductosLic(idPeriodo, periodo, yaTiene){
    const caja = document.getElementById('modalAgregarProductosLic');
    if(!caja) return;

    document.getElementById('prLicPeriodoId').value = idPeriodo;
    document.getElementById('subAgregarProductosLic').textContent = yaTiene
        ? 'Mes ' + periodo + ' — ya tiene uno cargado: el nuevo lo reemplaza.'
        : 'Mes ' + periodo + ' — falta este archivo, y sin el no se sabe de quien es cada licencia.';

    /* Todo en blanco: la ventana se reusa para cualquier mes. */
    document.getElementById('prLicArchivo').value = '';
    document.getElementById('prLicSusc').value = '[]';
    document.getElementById('prLicResumen').style.display = 'none';
    document.getElementById('prLicFilas').innerHTML = '';
    document.getElementById('prLicTotales').textContent = '';
    document.getElementById('prLicGuardar').disabled = true;
    document.getElementById('prLicHint').textContent =
        'En el portal de Microsoft: Facturacion \u2192 Productos \u2192 Exportar.';

    caja.classList.add('open');
    caja.setAttribute('aria-hidden', 'false');
}

function cerrarAgregarProductosLic(){
    const caja = document.getElementById('modalAgregarProductosLic');
    if(!caja) return;
    caja.classList.remove('open');
    caja.setAttribute('aria-hidden', 'true');
}

document.getElementById('prLicArchivo')?.addEventListener('change', function(){
    const archivo = this.files && this.files[0];
    const hint = document.getElementById('prLicHint');
    const guardar = document.getElementById('prLicGuardar');
    guardar.disabled = true;
    if(!archivo) return;

    hint.textContent = 'Leyendo el archivo...';
    const envio = new FormData();
    envio.append('archivo', archivo);
    envio.append('tipo', 'productos');

    fetch('analizar_licencias_ms.php', {method: 'POST', body: envio, cache: 'no-store'})
        .then(function(r){ return r.json(); })
        .then(function(res){
            if(!res || !res.ok){
                hint.textContent = (res && res.error) ? res.error : 'No se pudo leer el archivo.';
                return;
            }
            const susc = res.suscripciones || [];
            if(!susc.length){
                hint.textContent = 'El archivo no trae suscripciones. Revisa que sea el CSV de productos del tenant.';
                return;
            }
            document.getElementById('prLicSusc').value = JSON.stringify(susc);

            /* Una fila por tipo, con quien lo vende: es lo que hay que revisar. */
            const cuerpo = document.getElementById('prLicFilas');
            cuerpo.innerHTML = '';
            let totalCompradas = 0;
            (res.por_tipo || []).forEach(function(t){
                const provs = (t.proveedores || []);
                const suma = provs.reduce(function(a, p){ return a + (parseInt(p.compradas, 10) || 0); }, 0);
                totalCompradas += suma;
                const tr = document.createElement('tr');
                tr.innerHTML = '<td>' + escaparStl(t.tipo || '—') + (t.facturable ? '' : ' <span class="stl-hint">(gratis)</span>') + '</td>'
                             + '<td>' + escaparStl(provs.map(function(p){
                                   return p.proveedor + ' ' + (parseInt(p.compradas, 10) || 0);
                               }).join(' · ')) + '</td>'
                             + '<td style="text-align:right">' + suma + '</td>'
                             + '<td style="text-align:right">' + (parseInt(t.asignadas, 10) || 0) + '</td>';
                cuerpo.appendChild(tr);
            });
            document.getElementById('prLicResumen').style.display = '';

            let aviso = susc.length + ' suscripcion(es), ' + totalCompradas + ' licencias compradas en total.';
            const perfiles = res.perfiles || [];
            const sinNombre = perfiles.filter(function(p){ return !p.proveedor; });
            if(sinNombre.length){
                aviso += '  ·  OJO: ' + sinNombre.length + ' perfil(es) de facturacion sin proveedor conocido.';
            }
            if((res.sin_tipo || []).length){
                aviso += '  ·  ' + res.sin_tipo.length + ' producto(s) que el sistema no reconoce.';
            }
            document.getElementById('prLicTotales').textContent = aviso;

            hint.textContent = 'Leido: ' + susc.length + ' suscripcion(es).';
            guardar.disabled = false;
        })
        .catch(function(){ hint.textContent = 'No se pudo leer el archivo.'; });
});
/* Se eligió el archivo: se lee y se muestra lo que trae. */
document.getElementById('fcLicArchivo')?.addEventListener('change', function(){
    const archivo = this.files && this.files[0];
    const hint = document.getElementById('fcLicHint');
    const guardar = document.getElementById('fcLicGuardar');
    guardar.disabled = true;
    if(!archivo) return;

    hint.textContent = 'Leyendo la factura...';
    const envio = new FormData();
    envio.append('archivo', archivo);
    envio.append('tipo', 'factura');
    envio.append('proveedor', '');   /* lo dice el propio documento */

    fetch('analizar_licencias_ms.php', {method: 'POST', body: envio, cache: 'no-store'})
        .then(function(r){ return r.json(); })
        .then(function(res){
            if(!res || !res.ok){
                hint.textContent = (res && res.error) ? res.error : 'No se pudo leer la factura.';
                return;
            }
            /* Lo que se leyó se deja escrito en los campos, que quedan a la vista
               para revisarlo o corregirlo. Que el documento no diga el proveedor
               ya no tranca nada: se elige a mano. */
            const prov = String(res.proveedor || '').trim();
            const selProv = document.getElementById('fcLicProveedor');
            if(prov !== ''){
                const existe = Array.from(selProv.options).some(function(o){ return o.value === prov; });
                if(!existe){
                    const op = document.createElement('option');
                    op.value = prov; op.textContent = prov;
                    selProv.appendChild(op);
                }
                selProv.value = prov;
            }
            document.getElementById('fcLicNumero').value = String(res.factura_numero || '');
            document.getElementById('fcLicFecha').value = String(res.factura_fecha || '');
            document.getElementById('fcLicLineas').value = JSON.stringify(res.lineas || []);

            /* Lo que se leyó, para revisarlo antes de guardar. */
            const cuerpo = document.getElementById('fcLicFilas');
            cuerpo.innerHTML = '';
            let total = 0;
            (res.lineas || []).forEach(function(l){
                const monto = Number(l.valor_total) || 0;
                total += monto;
                const tr = document.createElement('tr');
                tr.innerHTML = '<td>' + escaparStl(l.tipo || l.producto || '—') + '</td>'
                             + '<td style="text-align:right">' + (parseInt(l.cantidad, 10) || 0) + '</td>'
                             + '<td style="text-align:right">$' + milesCompra(String(Math.round(monto))) + '</td>';
                cuerpo.appendChild(tr);
            });
            document.getElementById('fcLicResumen').style.display = '';

            const declarado = Number(res.total_declarado) || 0;
            let aviso = 'Suma de las líneas: $' + milesCompra(String(Math.round(total)));
            if(declarado > 0){
                aviso += '  ·  la factura declara $' + milesCompra(String(Math.round(declarado)));
                aviso += Math.abs(total - declarado) <= 2 ? '  ·  cuadra' : '  ·  NO cuadra, revísala';
            }
            document.getElementById('fcLicTotales').textContent = aviso;

            hint.textContent = (prov !== '' ? 'Factura de ' + prov : 'No dice de quién es: elígelo abajo')
                + (res.factura_numero ? '  ·  N° ' + res.factura_numero : '  ·  sin número: escríbelo')
                + (res.factura_fecha ? '  ·  del ' + res.factura_fecha : '')
                + '  ·  ' + (res.lineas || []).length + ' línea(s) reconocida(s)'
                + ((res.ignoradas || []).length ? ', ' + res.ignoradas.length + ' que no son licencias.' : '.');

            /* Hacen falta las dos cosas: líneas y proveedor. */
            fcLicRevisarGuardar();
        })
        .catch(function(){ hint.textContent = 'No se pudo leer la factura.'; });
});

/* Guardar necesita las dos cosas: que se hayan reconocido lineas y que se sepa
   de quien es la factura. El proveedor puede venir del documento o elegirse. */
function fcLicRevisarGuardar(){
    const guardar = document.getElementById('fcLicGuardar');
    if(!guardar) return;
    let lineas = [];
    try { lineas = JSON.parse(document.getElementById('fcLicLineas').value || '[]'); } catch(e){ lineas = []; }
    const prov = String(document.getElementById('fcLicProveedor').value || '').trim();
    guardar.disabled = !(lineas.length && prov !== '');
}
document.getElementById('fcLicProveedor')?.addEventListener('change', fcLicRevisarGuardar);

document.getElementById('formAgregarFacturaLic')?.addEventListener('submit', function(e){
    const prov = document.getElementById('fcLicProveedor').value;
    if(prov === ''){ e.preventDefault(); return; }
    if(!confirm('¿Agregar la factura de ' + prov + ' a este mes?')) e.preventDefault();
});

document.getElementById('modalAgregarFacturaLic')?.addEventListener('click', function(e){
    if(e.target.id === 'modalAgregarFacturaLic') cerrarAgregarFacturaLic();
});
</script>
<?php endif; ?>
</body>
</html>
