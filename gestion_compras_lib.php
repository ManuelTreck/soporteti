<?php
/*
   GESTIÓN DE COMPRAS - funciones compartidas

   Acá vive todo lo que necesitan la página (gestion_compras.php) y el
   entregador de adjuntos (descargar_gestion_compra.php).

   Por qué existe este archivo: las funciones equivalentes del módulo viejo
   están encerradas dentro de compras.php, que es una página completa de 3.800
   líneas. Incluirla desde acá ejecutaría toda esa página. Así que se replica el
   mismo criterio, con carpeta y nombres propios, sin tocar nada de lo que ya
   funciona.

   Este archivo no abre sesión ni conexión: lo incluye quien lo use con
   require_once, igual que papelera_lib.php.
*/

/* La carpeta de los PDF es la misma que usa compras.php, que ya tiene su
   .htaccess bloqueando el acceso directo por el navegador. */
const GC_DIR_ARCHIVOS = 'uploads/compras';
const GC_MAX_BYTES = 25 * 1024 * 1024;
const GC_TOPE_FILAS = 300;

/*
   Las categorías son las mismas que acepta bodega_items.categoria (es un enum
   en la base), así que lo que se elige acá entra derecho a bodega en vez de
   quedar todo como "Insumo".
*/
function categoriasGc(): array
{
    return ['Notebook', 'PC', 'Monitor', 'Teclado', 'Mouse', 'Periférico', 'Insumo'];
}

/* Devuelve la categoría tal como la escribe bodega, o 'Insumo' si no calza.
   En la grilla la categoría es texto libre, así que se aceptan las otras formas
   de nombrar lo mismo: "pantalla" es un monitor, "impresora" un periférico. */
function categoriaParaBodegaGc(?string $categoria): string
{
    $buscada = normalizarProductoGc((string)$categoria);
    if ($buscada === '') return 'Insumo';

    foreach (categoriasGc() as $valida) {
        if (normalizarProductoGc($valida) === $buscada) return $valida;
    }

    $equivalencias = [
        'Notebook'   => ['laptop', 'portatil', 'note book', 'notebooks'],
        'Monitor'    => ['pantalla', 'pantallas', 'display', 'monitores'],
        'PC'         => ['computador', 'computadora', 'desktop', 'cpu', 'torre', 'all in one', 'aio'],
        'Teclado'    => ['keyboard', 'teclados'],
        'Mouse'      => ['raton', 'mouses'],
        'Periférico' => ['periferico', 'perifericos', 'impresora', 'scanner', 'escaner', 'webcam',
                         'camara', 'audifono', 'audifonos', 'parlante', 'docking', 'dock', 'hub',
                         'adaptador', 'cable', 'disco', 'ssd', 'memoria', 'ram', 'switch',
                         'router', 'ups', 'proyector', 'lector'],
        'Insumo'     => ['insumos', 'toner', 'tinta', 'cartucho', 'resma', 'papel'],
    ];
    foreach ($equivalencias as $valida => $formas) {
        if (in_array($buscada, $formas, true)) return $valida;
    }
    return 'Insumo';
}

/*
   Identifica una cotización: el mismo proveedor con el mismo número es la misma,
   aunque se haya repartido en varias compras (4 notebooks para 4 personas). Se
   compara sin tildes ni mayúsculas, igual que los productos.
*/
function claveCotizacionGc(?string $proveedor, ?string $numero): string
{
    return normalizarProductoGc((string)$proveedor) . '|' . normalizarProductoGc((string)$numero);
}

/* ==========================================================================
   LAS TABLAS
   ========================================================================== */

function asegurarTablasGestionCompras(PDO $pdo): void
{
    /* La compra: una fila por cosa comprada. El proveedor y el número de
       cotización se guardan acá aunque también estén en el anexo: son el
       registro histórico y por ellos se filtra y se ordena la grilla. Una
       compra puede existir sin anexo (compra directa, sin comparación). */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS compras_gestion (
            id INT AUTO_INCREMENT PRIMARY KEY,
            fecha DATE NOT NULL,
            numero_cotizacion VARCHAR(60) DEFAULT NULL,
            proveedor VARCHAR(180) DEFAULT NULL,
            producto VARCHAR(255) NOT NULL,
            categoria VARCHAR(60) DEFAULT NULL,
            cantidad INT NOT NULL DEFAULT 1,
            precio_neto DECIMAL(14,2) DEFAULT NULL,
            usuario VARCHAR(180) DEFAULT NULL,
            observaciones VARCHAR(500) DEFAULT NULL,
            /* Lo que cierra la compra, todo junto en el anexo */
            numero_oc VARCHAR(60) DEFAULT NULL,
            archivo_oc VARCHAR(255) DEFAULT NULL,
            numero_factura VARCHAR(60) DEFAULT NULL,
            archivo_factura VARCHAR(255) DEFAULT NULL,
            motivo_eleccion VARCHAR(1000) DEFAULT NULL,
            a_bodega TINYINT(1) NOT NULL DEFAULT 1,
            bodega_item_id INT DEFAULT NULL,
            bodega_compra_id INT DEFAULT NULL,
            cantidad_cargada_bodega INT NOT NULL DEFAULT 0,
            bodega_aviso VARCHAR(255) DEFAULT NULL,
            creado_por VARCHAR(120) DEFAULT NULL,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            actualizado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_fecha (fecha),
            KEY idx_proveedor (proveedor),
            KEY idx_usuario (usuario),
            KEY idx_numero (numero_cotizacion),
            KEY idx_bodega_item (bodega_item_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* El anexo: a quiénes se les cotizó lo mismo. El UNIQUE de (compra_id,
       elegida) hace que la base misma impida dos elegidas en una compra,
       porque MySQL permite repetir NULL en un índice único. Ojo entonces:
       para cambiar de elegida hay que dejar en NULL las de esa compra ANTES
       de marcar la nueva. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS compras_gestion_cotizaciones (
            id INT AUTO_INCREMENT PRIMARY KEY,
            compra_id INT NOT NULL,
            orden INT NOT NULL DEFAULT 0,
            proveedor VARCHAR(180) NOT NULL,
            precio DECIMAL(14,2) DEFAULT NULL,
            numero_cotizacion VARCHAR(60) DEFAULT NULL,
            archivo VARCHAR(255) DEFAULT NULL,
            archivo_nombre VARCHAR(180) DEFAULT NULL,
            elegida TINYINT(1) DEFAULT NULL,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_elegida_por_compra (compra_id, elegida),
            KEY idx_compra (compra_id),
            KEY idx_proveedor_cot (proveedor),
            CONSTRAINT fk_cgc_compra FOREIGN KEY (compra_id)
                REFERENCES compras_gestion (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* Para las bases que ya tenían la tabla creada antes de que existieran la
       OC, la factura y el motivo. */
    foreach ([
        'numero_oc'       => "VARCHAR(60) DEFAULT NULL",
        'archivo_oc'      => "VARCHAR(255) DEFAULT NULL",
        'numero_factura'  => "VARCHAR(60) DEFAULT NULL",
        'archivo_factura' => "VARCHAR(255) DEFAULT NULL",
        'motivo_eleccion' => "VARCHAR(1000) DEFAULT NULL",
        'categoria'       => "VARCHAR(60) DEFAULT NULL",
    ] as $columna => $definicion) {
        gcAgregarColumnaSiFalta($pdo, 'compras_gestion', $columna, $definicion);
    }
}

/* Agrega una columna solo si no está: MySQL no tiene ADD COLUMN IF NOT EXISTS. */
function gcAgregarColumnaSiFalta(PDO $pdo, string $tabla, string $columna, string $definicion): void
{
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
                               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        $stmt->execute([$tabla, $columna]);
        if ((int)$stmt->fetchColumn() > 0) {
            return;
        }
        $pdo->exec("ALTER TABLE `$tabla` ADD COLUMN `$columna` $definicion");
    } catch (Throwable $e) {
        /* Si no se puede, el módulo sigue funcionando sin esa columna. */
    }
}

/* ==========================================================================
   TEXTOS, MONTOS Y FECHAS
   Mismo criterio que compras.php:23-53, para que los datos se vean igual en
   los dos módulos.
   ========================================================================== */

function textoGc($valor, int $max): string
{
    $valor = trim((string)($valor ?? ''));
    if ($valor === '') return '';
    return function_exists('mb_substr') ? mb_substr($valor, 0, $max, 'UTF-8') : substr($valor, 0, $max);
}

/* "759.900", "$759.900", "759900" y "759.900,50" entran todos igual.
   Devuelve null cuando no hay monto: null es "sin precio", distinto de 0,
   que significaría que salió gratis. */
function montoGc($valor): ?float
{
    $limpio = trim((string)($valor ?? ''));
    if ($limpio === '') return null;
    $limpio = str_replace(['$', ' ', '.'], '', $limpio);
    $limpio = str_replace(',', '.', $limpio);
    if ($limpio === '' || !is_numeric($limpio)) return null;
    return round((float)$limpio, 2);
}

function moneyGc($valor): string
{
    if ($valor === null || $valor === '') return '';
    return '$' . number_format((float)$valor, 0, ',', '.');
}

/* Deja la fecha en Y-m-d o devuelve '' si no sirve. */
function fechaInputGc($valor): string
{
    $valor = trim((string)($valor ?? ''));
    if ($valor === '') return '';
    $ts = strtotime($valor);
    return $ts === false ? '' : date('Y-m-d', $ts);
}

function fechaGc($valor): string
{
    $valor = trim((string)($valor ?? ''));
    if ($valor === '' || $valor === '0000-00-00') return '';
    $ts = strtotime($valor);
    return $ts === false ? '' : date('d-m-Y', $ts);
}

/* Quién está guardando, para dejar rastro. Mismo criterio que
   quienBorraPapelera() de papelera_lib.php. */
function quienGc(): string
{
    foreach (['nombre', 'nombre_usuario', 'usuario'] as $clave) {
        $valor = trim((string)($_SESSION[$clave] ?? ''));
        if ($valor !== '') return textoGc($valor, 120);
    }
    return 'Soporte IT';
}

/* ==========================================================================
   LOS ARCHIVOS (PDF de cada cotización)
   Réplica del criterio de compras.php:56-132.
   ========================================================================== */

function nombreArchivoSeguroGc(string $texto): string
{
    $texto = strtr($texto, [
        'á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n','ü'=>'u',
        'Á'=>'A','É'=>'E','Í'=>'I','Ó'=>'O','Ú'=>'U','Ñ'=>'N','Ü'=>'U',
    ]);
    $texto = preg_replace('/[^A-Za-z0-9_\- ]+/', '', $texto) ?? '';
    $texto = trim(preg_replace('/\s+/', '_', $texto) ?? '', '_');
    if ($texto === '') $texto = 'cotizacion';
    return substr($texto, 0, 40);
}

/*
   Saca de $_FILES['campo'] el archivo de UNA fila y lo devuelve con la forma
   de un archivo suelto, que es lo que espera guardarArchivoGc().

   Hace falta porque con name="cot_pdf[7]" PHP no entrega un arreglo de
   archivos, sino un archivo de arreglos:
     $_FILES['cot_pdf']['name'] = [7 => 'full.pdf', 9 => 'mtb.pdf']
*/
function archivoDeArregloGc($campo, $clave): array
{
    if (!is_array($campo) || !is_array($campo['name'] ?? null)) return [];
    if (!array_key_exists($clave, $campo['name'])) return [];
    return [
        'name'     => (string)($campo['name'][$clave] ?? ''),
        'type'     => (string)($campo['type'][$clave] ?? ''),
        'tmp_name' => (string)($campo['tmp_name'][$clave] ?? ''),
        'error'    => (int)($campo['error'][$clave] ?? UPLOAD_ERR_NO_FILE),
        'size'     => (int)($campo['size'][$clave] ?? 0),
    ];
}

/*
   Guarda el PDF y devuelve la ruta relativa que va a la base ('' si no venía
   ningún archivo). Valida en este orden: que la subida no haya fallado, que
   sea un archivo realmente subido, la extensión, el peso, y por último el
   contenido real con finfo (que la extensión diga .pdf no significa que lo sea).
*/
function guardarArchivoGc(array $archivo, int $compraId, string $slugBase): string
{
    $error = $archivo['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE || trim((string)($archivo['name'] ?? '')) === '') {
        return '';
    }
    if (in_array((int)$error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        throw new RuntimeException('El archivo de "' . $slugBase . '" supera el máximo permitido.');
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string)($archivo['tmp_name'] ?? ''))) {
        throw new RuntimeException('No se pudo recibir el archivo de "' . $slugBase . '". Intenta de nuevo.');
    }

    $permitidas = ['pdf', 'jpg', 'jpeg', 'png'];
    $mimesOk = ['application/pdf', 'image/jpeg', 'image/png'];

    $ext = strtolower(pathinfo(basename((string)$archivo['name']), PATHINFO_EXTENSION));
    if (!in_array($ext, $permitidas, true)) {
        throw new RuntimeException('La cotización de "' . $slugBase . '" debe ser PDF o imagen (pdf, jpg, png).');
    }
    if ((int)($archivo['size'] ?? 0) > GC_MAX_BYTES) {
        throw new RuntimeException('La cotización de "' . $slugBase . '" supera el máximo de 25 MB.');
    }

    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $mime = (string)finfo_file($finfo, (string)$archivo['tmp_name']);
            finfo_close($finfo);
            if ($mime !== '' && !in_array($mime, $mimesOk, true)) {
                throw new RuntimeException('El contenido del archivo de "' . $slugBase . '" no corresponde a un PDF o imagen.');
            }
        }
    }

    $dir = __DIR__ . '/' . GC_DIR_ARCHIVOS;
    if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
        throw new RuntimeException('No se pudo crear la carpeta ' . GC_DIR_ARCHIVOS . '.');
    }

    $nuevoNombre = 'gc_' . $compraId . '_anexo_' . date('Ymd_His') . '_'
        . nombreArchivoSeguroGc($slugBase) . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
    $destino = $dir . '/' . $nuevoNombre;

    if (!move_uploaded_file((string)$archivo['tmp_name'], $destino)) {
        throw new RuntimeException('No se pudo guardar el archivo en ' . GC_DIR_ARCHIVOS . '.');
    }

    return GC_DIR_ARCHIVOS . '/' . $nuevoNombre;
}

/* Borra un adjunto, solo si la ruta es de la carpeta del módulo. */
function borrarArchivoGc(?string $rutaRelativa): void
{
    $ruta = trim((string)$rutaRelativa);
    if ($ruta === '') return;
    if (strpos($ruta, GC_DIR_ARCHIVOS . '/') !== 0 || strpos($ruta, '..') !== false) return;
    $absoluta = __DIR__ . '/' . $ruta;
    if (is_file($absoluta)) @unlink($absoluta);
}

/* ==========================================================================
   EL ANEXO
   ========================================================================== */

/*
   Trae las cotizaciones de varias compras en una sola consulta, para poder
   volcarlas a la página con json_encode y que el anexo abra sin pedir nada al
   servidor (el patrón de data-record que usa todo el sistema).

   @return array<int, array<int, array>>  compra_id => filas
*/
function anexosDeCompras(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if ($ids === []) return [];

    $marcas = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("
        SELECT id, compra_id, orden, proveedor, precio, numero_cotizacion,
               archivo, archivo_nombre, elegida
        FROM compras_gestion_cotizaciones
        WHERE compra_id IN ($marcas)
        ORDER BY compra_id ASC, elegida DESC, precio ASC, id ASC
    ");
    $stmt->execute($ids);

    $porCompra = [];
    while ($fila = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $porCompra[(int)$fila['compra_id']][] = [
            'id'        => (int)$fila['id'],
            'proveedor' => (string)$fila['proveedor'],
            'precio'    => $fila['precio'] === null ? '' : (string)(int)round((float)$fila['precio']),
            'numero'    => (string)($fila['numero_cotizacion'] ?? ''),
            'archivo'   => (string)($fila['archivo'] ?? ''),
            'nombre'    => (string)($fila['archivo_nombre'] ?? ''),
            'elegida'   => ((int)($fila['elegida'] ?? 0) === 1) ? 1 : 0,
        ];
    }

    return $porCompra;
}

/* ==========================================================================
   BODEGA
   El único lugar del módulo que escribe en las tablas de bodega.
   El criterio de coincidencia de productos es el mismo de bodega.php:13-38,
   para que un producto no quede duplicado entre los dos módulos.
   ========================================================================== */

function limpiarProductoGc($texto): string
{
    $texto = trim((string)$texto);
    return preg_replace('/\s+/', ' ', $texto) ?? $texto;
}

function normalizarProductoGc($texto): string
{
    $texto = limpiarProductoGc($texto);
    $texto = function_exists('mb_strtolower') ? mb_strtolower($texto, 'UTF-8') : strtolower($texto);
    $texto = strtr($texto, [
        'á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n','ü'=>'u',
        'Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ú'=>'u','Ñ'=>'n','Ü'=>'u',
    ]);
    $texto = preg_replace('/[^a-z0-9]+/u', ' ', $texto) ?? $texto;
    return trim(preg_replace('/\s+/', ' ', $texto) ?? $texto);
}

function buscarItemBodegaGc(PDO $pdo, string $producto): ?array
{
    $buscado = normalizarProductoGc($producto);
    if ($buscado === '') return null;
    $stmt = $pdo->query("SELECT id, nombre, stock_actual FROM bodega_items ORDER BY id ASC");
    while ($fila = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (normalizarProductoGc((string)($fila['nombre'] ?? '')) === $buscado) {
            return $fila;
        }
    }
    return null;
}

function existeItemBodegaGc(PDO $pdo, int $itemId): bool
{
    if ($itemId <= 0) return false;
    $stmt = $pdo->prepare("SELECT id FROM bodega_items WHERE id = ? LIMIT 1");
    $stmt->execute([$itemId]);
    return (bool)$stmt->fetchColumn();
}

/*
   Deja bodega cuadrada con lo que dice la compra.

   La idempotencia sale de cantidad_cargada_bodega, que recuerda cuántas
   unidades de esta compra ya se sumaron al stock: siempre se aplica la
   diferencia contra la cantidad actual, nunca la cantidad completa. Por eso
   guardar dos veces la misma fila no duplica stock, y corregir de 2 a 3 suma
   1 y no 3.

   Se llama DESPUÉS de que la compra ya está guardada y con el commit hecho:
   PDO no permite transacciones anidadas y un intento dejaría la compra sin
   guardar. De ahí la guardia del principio.

   @return array{ok:bool, mensaje:string}
*/
function sincronizarBodegaGc(PDO $pdo, int $compraId): array
{
    if ($pdo->inTransaction()) {
        return ['ok' => false, 'mensaje' => 'Bodega no se puede sincronizar con una transacción abierta.'];
    }

    $stmt = $pdo->prepare("SELECT * FROM compras_gestion WHERE id = ? LIMIT 1");
    $stmt->execute([$compraId]);
    $compra = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$compra) {
        return ['ok' => false, 'mensaje' => 'La compra no existe.'];
    }

    /* Si no va a bodega y antes se había cargado, se devuelve el stock. */
    if ((int)$compra['a_bodega'] !== 1) {
        if ((int)$compra['cantidad_cargada_bodega'] > 0) {
            return revertirBodegaGc($pdo, $compraId);
        }
        return ['ok' => true, 'mensaje' => ''];
    }

    $producto = limpiarProductoGc((string)$compra['producto']);
    $cantidad = (int)$compra['cantidad'];
    if ($producto === '' || $cantidad <= 0) {
        return ['ok' => true, 'mensaje' => ''];
    }

    try {
        $pdo->beginTransaction();

        $itemViejo = (int)($compra['bodega_item_id'] ?? 0);
        $yaCargado = (int)($compra['cantidad_cargada_bodega'] ?? 0);
        $compraBodegaId = (int)($compra['bodega_compra_id'] ?? 0);

        /* Si alguien borró el artículo desde bodega, esta compra vuelve a
           contar como no cargada: no tiene sentido restarle a algo que no está. */
        if ($itemViejo > 0 && !existeItemBodegaGc($pdo, $itemViejo)) {
            $itemViejo = 0;
            $yaCargado = 0;
            $compraBodegaId = 0;
        }

        /* bodega_items.nombre es varchar(150) y el producto acepta 255. */
        $nombreBodega = function_exists('mb_substr') ? mb_substr($producto, 0, 150, 'UTF-8') : substr($producto, 0, 150);

        $encontrado = buscarItemBodegaGc($pdo, $nombreBodega);
        if ($encontrado) {
            $itemNuevo = (int)$encontrado['id'];
        } else {
            /* categoria es un enum NOT NULL sin valor por omisión. Se usa la que
               eligió el usuario en la grilla y, si no calza con las que acepta
               bodega, 'Insumo', que es el valor que ya usa bodega.php. */
            $catBodega = categoriaParaBodegaGc((string)($compra['categoria'] ?? ''));
            $pdo->prepare("INSERT INTO bodega_items (nombre, categoria, stock_actual, stock_minimo, precio_unitario)
                           VALUES (?, ?, 0, 0, 0)")->execute([$nombreBodega, $catBodega]);
            $itemNuevo = (int)$pdo->lastInsertId();
        }

        /* Le cambiaron el producto y ahora apunta a otro artículo: se devuelve
           lo cargado al anterior antes de cargarlo al nuevo. */
        $avisoTope = '';
        if ($itemViejo > 0 && $itemViejo !== $itemNuevo && $yaCargado > 0) {
            $pdo->prepare("UPDATE bodega_items SET stock_actual = GREATEST(0, stock_actual - ?) WHERE id = ?")
                ->execute([$yaCargado, $itemViejo]);
            if ($compraBodegaId > 0) {
                $pdo->prepare("DELETE FROM bodega_compras WHERE id = ? AND item_id = ?")
                    ->execute([$compraBodegaId, $itemViejo]);
            }
            $yaCargado = 0;
            $compraBodegaId = 0;
        }

        $diferencia = $cantidad - $yaCargado;
        if ($diferencia > 0) {
            $pdo->prepare("UPDATE bodega_items SET stock_actual = stock_actual + ? WHERE id = ?")
                ->execute([$diferencia, $itemNuevo]);
        } elseif ($diferencia < 0) {
            /* Se topa en 0: si alguien ya entregó el artículo, dejar el stock
               negativo rompería las alertas de stock mínimo de bodega. */
            $stmtStock = $pdo->prepare("SELECT stock_actual FROM bodega_items WHERE id = ? LIMIT 1");
            $stmtStock->execute([$itemNuevo]);
            $stockActual = (int)$stmtStock->fetchColumn();
            if ($stockActual + $diferencia < 0) {
                $avisoTope = 'El stock quedó en 0: había menos unidades de las que esta compra había sumado.';
            }
            $pdo->prepare("UPDATE bodega_items SET stock_actual = GREATEST(0, stock_actual + ?) WHERE id = ?")
                ->execute([$diferencia, $itemNuevo]);
        }

        /* El comprobante en bodega_compras. documento_referencia es la segunda
           red contra duplicados: aunque se perdiera bodega_compra_id, por la
           referencia se encuentra la fila y se actualiza en vez de insertar otra. */
        $referencia = 'GC-' . $compraId;
        /* precio_neto es el total de la línea; bodega guarda el costo de UNA
           unidad, así que se divide. costo_unitario es decimal(10,2): más que
           eso no entra. */
        $totalLinea = (float)($compra['precio_neto'] ?? 0);
        $costo = min(99999999.99, $cantidad > 0 ? $totalLinea / $cantidad : $totalLinea);
        $fecha = fechaInputGc((string)$compra['fecha']);
        if ($fecha === '') $fecha = date('Y-m-d');
        $comentario = 'Gestión de compras #' . $compraId
            . ' · ' . (trim((string)$compra['proveedor']) !== '' ? $compra['proveedor'] : 'sin proveedor')
            . (trim((string)$compra['numero_cotizacion']) !== '' ? ' · Cot. ' . $compra['numero_cotizacion'] : '')
            . (trim((string)$compra['usuario']) !== '' ? ' · para ' . $compra['usuario'] : '');

        if ($compraBodegaId <= 0) {
            $stmtRef = $pdo->prepare("SELECT id FROM bodega_compras WHERE documento_referencia = ? LIMIT 1");
            $stmtRef->execute([$referencia]);
            $compraBodegaId = (int)$stmtRef->fetchColumn();
        }

        if ($compraBodegaId > 0) {
            $pdo->prepare("UPDATE bodega_compras
                              SET item_id = ?, cantidad = ?, costo_unitario = ?, fecha_compra = ?, comentario = ?
                            WHERE id = ?")
                ->execute([$itemNuevo, $cantidad, $costo, $fecha, $comentario, $compraBodegaId]);
        } else {
            $pdo->prepare("INSERT INTO bodega_compras
                              (item_id, cantidad, costo_unitario, fecha_compra, documento_referencia, comentario)
                           VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$itemNuevo, $cantidad, $costo, $fecha, $referencia, $comentario]);
            $compraBodegaId = (int)$pdo->lastInsertId();
        }

        $pdo->prepare("UPDATE compras_gestion
                          SET bodega_item_id = ?, bodega_compra_id = ?,
                              cantidad_cargada_bodega = ?, bodega_aviso = ?
                        WHERE id = ?")
            ->execute([$itemNuevo, $compraBodegaId, $cantidad, ($avisoTope !== '' ? $avisoTope : null), $compraId]);

        $pdo->commit();
        return ['ok' => true, 'mensaje' => $avisoTope];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $aviso = textoGc('No se pudo cargar a bodega: ' . $e->getMessage(), 255);
        try {
            $pdo->prepare("UPDATE compras_gestion SET bodega_aviso = ? WHERE id = ?")->execute([$aviso, $compraId]);
        } catch (Throwable $e2) {
            // Si tampoco se puede anotar el aviso, se informa igual al volver.
        }
        return ['ok' => false, 'mensaje' => $aviso];
    }
}

/*
   Devuelve a bodega lo que esta compra había sumado y borra su comprobante.
   Se usa al desmarcar "a bodega" y al eliminar la compra. En el borrado tiene
   que correr ANTES de mandar la compra a la papelera, así el respaldo queda
   con los contadores en cero y al recuperarla no vuelve contando stock que ya
   se devolvió.

   @return array{ok:bool, mensaje:string}
*/
function revertirBodegaGc(PDO $pdo, int $compraId): array
{
    if ($pdo->inTransaction()) {
        return ['ok' => false, 'mensaje' => 'Bodega no se puede revertir con una transacción abierta.'];
    }

    $stmt = $pdo->prepare("SELECT bodega_item_id, bodega_compra_id, cantidad_cargada_bodega
                           FROM compras_gestion WHERE id = ? LIMIT 1");
    $stmt->execute([$compraId]);
    $compra = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$compra) {
        return ['ok' => false, 'mensaje' => 'La compra no existe.'];
    }

    $itemId = (int)($compra['bodega_item_id'] ?? 0);
    $compraBodegaId = (int)($compra['bodega_compra_id'] ?? 0);
    $cargado = (int)($compra['cantidad_cargada_bodega'] ?? 0);

    if ($itemId <= 0 && $compraBodegaId <= 0 && $cargado === 0) {
        return ['ok' => true, 'mensaje' => ''];
    }

    try {
        $pdo->beginTransaction();

        $aviso = '';
        if ($itemId > 0 && $cargado > 0 && existeItemBodegaGc($pdo, $itemId)) {
            $stmtStock = $pdo->prepare("SELECT stock_actual FROM bodega_items WHERE id = ? LIMIT 1");
            $stmtStock->execute([$itemId]);
            $stockActual = (int)$stmtStock->fetchColumn();
            if ($stockActual < $cargado) {
                $aviso = 'El stock de bodega quedó en 0: ya se habían entregado unidades de esta compra.';
            }
            $pdo->prepare("UPDATE bodega_items SET stock_actual = GREATEST(0, stock_actual - ?) WHERE id = ?")
                ->execute([$cargado, $itemId]);
        }

        if ($compraBodegaId > 0) {
            $pdo->prepare("DELETE FROM bodega_compras WHERE id = ?")->execute([$compraBodegaId]);
        } else {
            $pdo->prepare("DELETE FROM bodega_compras WHERE documento_referencia = ?")->execute(['GC-' . $compraId]);
        }

        $pdo->prepare("UPDATE compras_gestion
                          SET bodega_item_id = NULL, bodega_compra_id = NULL,
                              cantidad_cargada_bodega = 0, bodega_aviso = ?
                        WHERE id = ?")
            ->execute([($aviso !== '' ? $aviso : null), $compraId]);

        $pdo->commit();
        return ['ok' => true, 'mensaje' => $aviso];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['ok' => false, 'mensaje' => 'No se pudo devolver el stock a bodega: ' . $e->getMessage()];
    }
}
