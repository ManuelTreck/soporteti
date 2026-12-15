<?php
/*
   GESTIÓN DE COMPRAS

   Dos niveles, como se trabajaba en las planillas:

   1. La grilla: una fila por compra. Se acumula y queda como el historial de
      todo lo comprado. Se aprieta "Agregar compra" y aparece una fila en
      blanco para escribir ahí mismo.

   2. El anexo de cada compra: a qué proveedores se les cotizó lo mismo, con su
      precio, su número de cotización y el PDF. Es el respaldo de por qué se le
      compró a ese y no a otro. La cotización marcada como elegida baja sus
      datos a la fila de la compra.

   Además, cada compra suma al inventario de bodega, así no hay que cargar lo
   mismo dos veces. Todo eso vive en gestion_compras_lib.php.

   Este módulo es aparte del "Control de Facturas/Compras" (compras.php): no
   comparte tablas ni lo modifica.
*/
require 'conexion.php';
require 'auth.php';
require_once 'gestion_compras_lib.php';
require_once 'carpetas_compras_lib.php';
require_once 'papelera_lib.php';
require 'tablero_lib.php';   /* el tablero de "Por comprar": mismo motor que el de la portada */

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

try {
    asegurarTablasGestionCompras($pdo);
} catch (Throwable $e) {
    die('Error preparando el módulo de gestión de compras: ' . h($e->getMessage()));
}

$mensaje = '';
$tipoMensaje = 'ok';

/*
   Vuelve a la página conservando los filtros y el anexo abierto.

   Los guardados no llevan mensaje: si algo salió bien, se ve en la grilla. Solo
   viajan los errores y los avisos de bodega, y para esos se usa un flag propio
   ('error' o 'aviso'), así una URL vieja con ?ok=guardado&m=... no puede volver
   a mostrar un cartel de "listo" al recargar.
*/
function volverGc(string $ok, string $texto = '', int $anexo = 0): void
{
    if ($ok !== 'error' && $texto !== '') {
        $ok = 'aviso';
    }
    $partes = ['ok=' . rawurlencode($ok)];
    if ($texto !== '' && ($ok === 'error' || $ok === 'aviso')) {
        $partes[] = 'm=' . rawurlencode($texto);
    }
    if ($anexo > 0) $partes[] = 'anexo=' . $anexo;
    foreach (['q', 'desde', 'hasta'] as $filtro) {
        $valor = trim((string)($_POST['volver_' . $filtro] ?? ''));
        if ($valor !== '') $partes[] = $filtro . '=' . rawurlencode($valor);
    }
    header('Location: gestion_compras.php?' . implode('&', $partes));
    exit;
}

/* El tablero de "Por comprar": deja la tabla lista y atiende lo suyo (agregar,
   cambiar de estado y borrar). Va antes del bloque de abajo porque responde y
   corta, y porque el tablero lo usa cualquiera que entre, igual que el de la
   portada; la grilla de compras sigue siendo solo para admin. */
tableroPreparar($pdo);
tableroAtenderPeticiones($pdo, 'gestion_compras.php');

/* ==========================================================================
   EL INFORME DEL MES (Excel)
   Las compras del mes con sus valores: una fila por carpeta, con la fecha y el
   monto de su factura. Se baja desde el botón "Informe del mes".
   ========================================================================== */
if (isset($_GET['informe_mes'])) {
    bloquearSiNoAdmin();
    asegurarTablasCarpetas($pdo);
    if (!preg_match('/^(\d{4})-(\d{2})$/', (string)$_GET['informe_mes'], $mm)) die('Mes no válido.');
    $anioInf = (int)$mm[1];
    $mesInf = (int)$mm[2];
    $nombresMes = [1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
    $etiquetaMes = ($nombresMes[$mesInf] ?? $mesInf) . ' ' . $anioInf;
    $inf = informeMensualCarpetas($pdo, $anioInf, $mesInf);
    $pesos = fn($v) => $v === null || $v === '' ? '' : '$ ' . number_format((float)$v, 0, ',', '.');

    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="compras_' . sprintf('%04d-%02d', $anioInf, $mesInf) . '.xls"');
    header('Cache-Control: max-age=0');
    echo "\xEF\xBB\xBF";
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>
        table{border-collapse:collapse;font-family:Arial,Helvetica,sans-serif;font-size:12px}
        th{background:#111;color:#ffc107;font-weight:900;text-transform:uppercase;border:1px solid #555;padding:7px}
        td{border:1px solid #ccc;padding:6px;vertical-align:top}
        td.num{mso-number-format:"\$\ \#\,\#\#0";text-align:right}
        td.txt{mso-number-format:"\@"}
        tr.total td{font-weight:900;background:#fff4d6}
        .titulo{font-size:18px;font-weight:900}.meta{font-size:12px;color:#444}
    </style></head><body>';
    echo '<div class="titulo">Compras de ' . h($etiquetaMes) . '</div>';
    echo '<div class="meta">Generado el ' . h(date('d-m-Y H:i')) . ' · ' . count($inf['filas']) . ' compra(s) · fecha y monto según la factura de cada carpeta</div><br>';

    echo '<table><thead><tr><th>Fecha</th><th>Compra (carpeta)</th><th>Para quién</th><th>Sucursal</th><th>Proveedor</th>'
       . '<th>OC N°</th><th>Factura N°</th><th>Neto</th><th>IVA</th><th>Total</th><th>Origen del monto</th></tr></thead><tbody>';
    $tNeto = 0; $tIva = 0; $tTotal = 0;
    $porProveedor = []; $porSucursal = [];
    foreach ($inf['filas'] as $c) {
        $neto = $c['monto_neto'] !== null ? (float)$c['monto_neto'] : null;
        $total = $c['monto_total'] !== null ? (float)$c['monto_total'] : null;
        $iva = ($neto !== null && $total !== null) ? $total - $neto : null;
        $tNeto += (float)$neto; $tIva += (float)$iva; $tTotal += (float)$total;
        $prov = trim((string)$c['proveedor']) !== '' ? (string)$c['proveedor'] : 'Sin proveedor';
        $porProveedor[$prov] = ($porProveedor[$prov] ?? 0) + (float)$neto;
        /* Una vez cada sucursal, aunque venga escrita con otras mayúsculas ("Sala de ventas"). */
        $sucs = [];
        foreach ($c['sucursales'] as $sx) $sucs[mb_strtolower(trim($sx), 'UTF-8')] = $sucs[mb_strtolower(trim($sx), 'UTF-8')] ?? trim($sx);
        $sucs = array_values($sucs);
        $suc = $sucs ? implode(', ', $sucs) : 'Sin asignar';
        $porSucursal[$suc] = ($porSucursal[$suc] ?? 0) + (float)$neto;
        echo '<tr>'
           . '<td class="txt">' . h(date('d-m-Y', strtotime((string)$c['fecha_compra']))) . '</td>'
           . '<td>' . h($c['nombre']) . '</td>'
           . '<td>' . h($c['personas'] ? implode(', ', $c['personas']) : 'Sin asignar') . '</td>'
           . '<td>' . h($suc) . '</td>'
           . '<td>' . h($prov) . '</td>'
           . '<td class="txt">' . h((string)($c['numero_oc'] ?? '')) . '</td>'
           . '<td class="txt">' . h($c['facturas']) . '</td>'
           . '<td class="num">' . ($neto !== null ? (int)$neto : '') . '</td>'
           . '<td class="num">' . ($iva !== null ? (int)$iva : '') . '</td>'
           . '<td class="num">' . ($total !== null ? (int)$total : '') . '</td>'
           . '<td>' . ($c['valores_origen'] === 'mano' ? 'Escrito a mano' : 'Leído de la factura') . '</td>'
           . '</tr>';
    }
    echo '<tr class="total"><td colspan="7">TOTAL ' . h(mb_strtoupper($etiquetaMes, 'UTF-8')) . '</td>'
       . '<td class="num">' . (int)$tNeto . '</td><td class="num">' . (int)$tIva . '</td><td class="num">' . (int)$tTotal . '</td><td></td></tr>';
    echo '</tbody></table><br>';

    /* Dos resúmenes chicos, para leerlo de un vistazo. */
    arsort($porSucursal);
    echo '<table><thead><tr><th>Sucursal</th><th>Neto</th></tr></thead><tbody>';
    foreach ($porSucursal as $s => $v) echo '<tr><td>' . h($s) . '</td><td class="num">' . (int)$v . '</td></tr>';
    echo '</tbody></table><br>';
    arsort($porProveedor);
    echo '<table><thead><tr><th>Proveedor</th><th>Neto</th></tr></thead><tbody>';
    foreach ($porProveedor as $p => $v) echo '<tr><td>' . h($p) . '</td><td class="num">' . (int)$v . '</td></tr>';
    echo '</tbody></table>';

    if ($inf['sin_fecha']) {
        echo '<br><div class="meta"><b>No entran porque no tienen fecha de compra</b> (no hay factura legible y no se escribió a mano): '
           . h(implode(', ', $inf['sin_fecha'])) . '.</div>';
    }
    echo '</body></html>';
    exit;
}

// ==========================================================================
// ACCIONES (POST). Patrón PRG: se guarda y se redirige, así F5 no repite.
// ==========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bloquearSiNoAdmin();
    $accion = (string)($_POST['accion'] ?? '');

    /* ==================================================================
       LAS CARPETAS DE COMPRAS (pedidos en JSON)

       Un archivo por pedido: el servidor acepta 20 archivos y 40 MB por
       envío, y COMPRAS FINALIZADAS trae más de 70 archivos. Así además la
       barra de avance dice por dónde va.
       ================================================================== */
    if (strpos($accion, 'carp_') === 0) {
        header('Content-Type: application/json; charset=utf-8');
        $responder = function (array $datos, int $codigo = 200) {
            http_response_code($codigo);
            echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        };
        if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            $responder(['ok' => false, 'error' => 'El archivo supera el máximo del servidor (' . ini_get('post_max_size') . ').'], 413);
        }
        try {
            asegurarTablasCarpetas($pdo);
            $id = (int)($_POST['id'] ?? 0);

            if ($accion === 'carp_listar') {
                $responder(['ok' => true, 'carpetas' => listarCarpetas($pdo)]);
            }

            /* La carpeta con ese nombre, o una nueva. */
            if ($accion === 'carp_abrir') {
                $responder(['ok' => true] + abrirOCrearCarpeta($pdo, (string)($_POST['nombre'] ?? '')));
            }

            if ($accion === 'carp_subir') {
                $st = $pdo->prepare("SELECT COUNT(*) FROM compras_carpetas WHERE id = ?");
                $st->execute([$id]);
                if ((int)$st->fetchColumn() === 0) throw new RuntimeException('Esa carpeta ya no existe.');
                $estado = guardarArchivoEnCarpeta($pdo, $id, (array)($_FILES['archivo'] ?? []));
                $responder(['ok' => true, 'estado' => $estado]);
            }

            /* Cambiar el nombre de la carpeta. */
            if ($accion === 'carp_renombrar') {
                $nombre = textoGc($_POST['nombre'] ?? '', 200);
                if ($nombre === '') throw new RuntimeException('La carpeta necesita un nombre.');
                $st = $pdo->prepare("SELECT COUNT(*) FROM compras_carpetas WHERE nombre = ? AND id <> ?");
                $st->execute([$nombre, $id]);
                if ((int)$st->fetchColumn() > 0) throw new RuntimeException('Ya hay otra carpeta que se llama "' . $nombre . '".');
                $pdo->prepare("UPDATE compras_carpetas SET nombre = ? WHERE id = ?")->execute([$nombre, $id]);
                $responder(['ok' => true]);
            }

            /* Para cuántas personas es la compra. */
            if ($accion === 'carp_cantidad') {
                $st = $pdo->prepare("SELECT COUNT(*) FROM compras_carpetas WHERE id = ?");
                $st->execute([$id]);
                if ((int)$st->fetchColumn() === 0) throw new RuntimeException('Esa carpeta ya no existe.');
                $responder(['ok' => true, 'cantidad' => fijarCantidadPersonas($pdo, $id, (int)($_POST['cantidad'] ?? 1))]);
            }

            /* Una persona del maestro (por su RUT) en un puesto de la compra. Vacío
               deja ese puesto sin asignar. */
            if ($accion === 'carp_persona') {
                $responder(['ok' => true, 'persona' => asignarPersonaCarpeta($pdo, $id,
                    (int)($_POST['posicion'] ?? -1), (string)($_POST['rut'] ?? ''), (string)($_POST['sucursal'] ?? ''))]);
            }

            /* Quitar va a la papelera, igual que una compra: se puede recuperar.
               El archivo sigue en el disco. */
            if ($accion === 'carp_quitar_archivo') {
                $st = $pdo->prepare("SELECT a.nombre, a.carpeta_id, c.nombre AS carpeta FROM compras_carpetas_archivos a
                                       JOIN compras_carpetas c ON c.id = a.carpeta_id WHERE a.id = ?");
                $st->execute([$id]);
                $a = $st->fetch(PDO::FETCH_ASSOC);
                if (!$a) throw new RuntimeException('Ese archivo ya no está.');
                if (!enviarAPapelera($pdo, 'gestion_compras', 'compras_carpetas_archivos', $id,
                        textoGc('Archivo: ' . $a['nombre'] . ' · carpeta ' . $a['carpeta'], 200))) {
                    throw new RuntimeException('No se pudo mandar a la papelera.');
                }
                /* Si era la factura, la fecha y el monto se vuelven a leer. */
                try { leerValoresDeFacturas($pdo, (int)$a['carpeta_id']); } catch (Throwable $e) { }
                $responder(['ok' => true, 'valores' => valoresCarpeta($pdo, (int)$a['carpeta_id'])]);
            }

            /* Fecha y monto de la compra escritos a mano. Todo vacío vuelve a leer la factura. */
            /* El número de OC escrito a mano. Vacío vuelve a sacarlo de los archivos. */
            if ($accion === 'carp_oc') {
                guardarOcAMano($pdo, $id, (string)($_POST['oc'] ?? ''));
                $responder(['ok' => true, 'valores' => valoresCarpeta($pdo, $id)]);
            }

            if ($accion === 'carp_valores') {
                guardarValoresAMano($pdo, $id, (string)($_POST['fecha'] ?? ''), (string)($_POST['neto'] ?? ''), (string)($_POST['proveedor'] ?? ''));
                $responder(['ok' => true, 'valores' => valoresCarpeta($pdo, $id)]);
            }

            if ($accion === 'carp_borrar') {
                $st = $pdo->prepare("SELECT nombre FROM compras_carpetas WHERE id = ?");
                $st->execute([$id]);
                $nombre = $st->fetchColumn();
                if ($nombre === false) throw new RuntimeException('Esa carpeta ya no existe.');
                if (!enviarAPapelera($pdo, 'gestion_compras', 'compras_carpetas', $id,
                        textoGc('Carpeta: ' . $nombre, 200), '',
                        [['tabla' => 'compras_carpetas_archivos', 'columna' => 'carpeta_id'],
                         ['tabla' => 'compras_carpetas_personas', 'columna' => 'carpeta_id']])) {
                    throw new RuntimeException('No se pudo mandar a la papelera.');
                }
                $responder(['ok' => true]);
            }

            throw new RuntimeException('Pedido desconocido.');
        } catch (Throwable $e) {
            $responder(['ok' => false, 'error' => $e->getMessage()], 400);
        }
    }

    /* ------------------------------------------------ guardar la grilla */
    if ($accion === 'guardar_grilla') {
        $ids = is_array($_POST['fila_id'] ?? null) ? $_POST['fila_id'] : [];
        /* Lo que se eligió en el diálogo de guardado vale para todas las filas
           de este envío: o van también al inventario, o quedan solo acá. */
        $aBodega = ((string)($_POST['destino'] ?? 'ambos') === 'solo_compras') ? 0 : 1;
        $columnas = ['fila_fecha', 'fila_numero', 'fila_proveedor', 'fila_categoria',
                     'fila_producto', 'fila_cantidad', 'fila_precio', 'fila_usuario'];

        /* Si PHP recortó el envío por max_input_vars, las columnas dejan de
           calzar con las filas. Se aborta antes de escribir: es preferible no
           guardar nada a guardar filas mezcladas. */
        foreach ($columnas as $columna) {
            foreach (array_keys($ids) as $clave) {
                if (!isset($_POST[$columna][$clave])) {
                    volverGc('error', 'Se enviaron demasiadas filas de una vez y el servidor recortó el envío. Guarda por tandas más chicas.');
                }
            }
        }

        /* El PDF que se subió en la grilla para llenar la fila viaja con ella y
           queda guardado como la cotización del proveedor al que se le compró:
           así no hay que subirlo de nuevo dentro del anexo. */
        $campoCot = $_FILES['fila_cotizacion'] ?? null;
        /* La orden de compra viaja igual que la cotizacion, con su fila. */
        $campoOc = $_FILES['fila_oc'] ?? null;
        $topeArchivos = (int)ini_get('max_file_uploads');
        $cuantosArchivos = 0;
        foreach ([$campoCot, $campoOc] as $campoPdf) {
            if (is_array($campoPdf) && is_array($campoPdf['name'] ?? null)) {
                $cuantosArchivos += count($campoPdf['name']);
            }
        }
        if ($topeArchivos > 0 && $cuantosArchivos > $topeArchivos) {
            volverGc('error', 'Demasiados PDF de una vez (el servidor acepta ' . $topeArchivos . '). Guarda por tandas.');
        }

        $tocadas = [];
        $guardadas = [];
        $conCotizacion = [];
        $conOc = [];
        $creadas = 0;
        $editadas = 0;
        /* Si se apretó el anexo de una fila sin guardar, acá viene su clave y al
           terminar se vuelve con ese anexo abierto. */
        $claveAnexo = (string)($_POST['abrir_anexo'] ?? '');
        $idParaAnexo = 0;

        try {
            $pdo->beginTransaction();

            foreach (array_slice($ids, 0, GC_TOPE_FILAS, true) as $clave => $idCrudo) {
                $id        = (int)$idCrudo;
                $fecha     = fechaInputGc($_POST['fila_fecha'][$clave] ?? '');
                $numero    = textoGc($_POST['fila_numero'][$clave] ?? '', 60);
                $proveedor = textoGc($_POST['fila_proveedor'][$clave] ?? '', 180);
                $categoria = textoGc($_POST['fila_categoria'][$clave] ?? '', 60);
                $producto  = textoGc($_POST['fila_producto'][$clave] ?? '', 255);
                $cantidad  = max(1, (int)($_POST['fila_cantidad'][$clave] ?? 1));
                $precio    = montoGc($_POST['fila_precio'][$clave] ?? '');
                $usuario   = textoGc($_POST['fila_usuario'][$clave] ?? '', 180);

                /* Apretó "Agregar compra" y no escribió nada: se ignora en
                   silencio, no es un error. */
                if ($id === 0 && $producto === '' && $proveedor === '' && $precio === null) {
                    continue;
                }
                if ($producto === '') {
                    throw new RuntimeException('Cada compra necesita el producto. Revisa las filas que estás editando.');
                }
                if ($fecha === '') {
                    throw new RuntimeException('Cada compra necesita la fecha. Revisa las filas que estás editando.');
                }

                if ($id > 0) {
                    $pdo->prepare("UPDATE compras_gestion
                                      SET fecha = ?, numero_cotizacion = ?, proveedor = ?, categoria = ?,
                                          producto = ?, cantidad = ?, precio_neto = ?, usuario = ?, a_bodega = ?
                                    WHERE id = ?")
                        ->execute([$fecha, $numero, $proveedor, $categoria, $producto, $cantidad, $precio, $usuario, $aBodega, $id]);
                    $editadas++;
                } else {
                    $pdo->prepare("INSERT INTO compras_gestion
                                      (fecha, numero_cotizacion, proveedor, categoria, producto, cantidad,
                                       precio_neto, usuario, a_bodega, creado_por)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                        ->execute([$fecha, $numero, $proveedor, $categoria, $producto, $cantidad, $precio, $usuario, $aBodega, quienGc()]);
                    $id = (int)$pdo->lastInsertId();
                    $creadas++;
                }
                $tocadas[] = $id;
                /* Es la fila cuyo anexo se pidió abrir. */
                if ($claveAnexo !== '' && (string)$clave === $claveAnexo) {
                    $idParaAnexo = $id;
                }
                /* Los datos que necesita el anexo. El PDF se guarda después del
                   commit, porque una fila nueva recién ahora tiene su id y
                   move_uploaded_file no se deshace con un rollback. */
                $guardadas[$clave] = [
                    'id' => $id, 'proveedor' => $proveedor,
                    'numero' => $numero, 'precio' => $precio,
                ];
                if (archivoDeArregloGc($campoCot, $clave) !== []) {
                    $conCotizacion[$clave] = true;
                }
                if (archivoDeArregloGc($campoOc, $clave) !== []) {
                    $conOc[$clave] = true;
                }

                /* El por que se le compro a este proveedor, cuando viene escrito
                   desde el registro guiado. Vacio no pisa lo que ya estaba. */
                $motivoFila = textoGc($_POST['fila_motivo'][$clave] ?? '', 1000);
                if ($motivoFila !== '') {
                    $pdo->prepare("UPDATE compras_gestion SET motivo_eleccion = ? WHERE id = ?")
                        ->execute([$motivoFila, $id]);
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            volverGc('error', $e->getMessage());
        }

        $avisos = [];

        /*
           La cotización en PDF. Va después del commit porque una fila nueva recién
           ahora tiene id y move_uploaded_file no se deshace con un rollback.

           Una misma cotización se reparte en varias filas (4 notebooks son 4
           compras, una por persona), y el PDF se sube UNA sola vez: acá se guarda
           en disco y se le cuelga a todas las filas de esa cotización, para no ir
           una por una. Además el tope de subidas del servidor son 20 archivos por
           envío, así que mandarlo repetido tampoco alcanzaría.

           Un PDF ya guardado no se reemplaza ni se borra nunca.
        */
        $pdfDeLaCotizacion = [];   /* proveedor|numero  =>  ruta y nombre en disco */
        foreach (array_keys($conCotizacion) as $clave) {
            $datos = $guardadas[$clave] ?? null;
            if ($datos === null || (int)$datos['id'] <= 0) continue;

            $archivo = archivoDeArregloGc($campoCot, $clave);
            if ($archivo === []) continue;

            try {
                $slug = (string)$datos['proveedor'] !== '' ? (string)$datos['proveedor'] : 'cotizacion';
                $ruta = guardarArchivoGc($archivo, (int)$datos['id'], $slug);
                if ($ruta === '') continue;
                $pdfDeLaCotizacion[claveCotizacionGc($datos['proveedor'], $datos['numero'])] = [
                    'ruta' => $ruta,
                    'nombre' => textoGc((string)$archivo['name'], 180),
                ];
            } catch (Throwable $e) {
                $avisos[] = 'La compra se guardó, pero su cotización en PDF no: ' . $e->getMessage();
            }
        }

        /*
           LA ORDEN DE COMPRA, IGUAL QUE LA COTIZACION

           Se sube una vez y se le cuelga a todas las compras de la misma
           cotizacion: cuatro notebooks pedidos con una sola OC quedan las cuatro
           con ese PDF, sin gastar cuatro subidas del tope del servidor.

           Solo se pone si la compra no tenia OC: un archivo ya guardado no se
           reemplaza nunca desde aca.
        */
        $pdfDeLaOc = [];
        foreach (array_keys($conOc) as $clave) {
            $datos = $guardadas[$clave] ?? null;
            if ($datos === null || (int)$datos['id'] <= 0) continue;

            $archivo = archivoDeArregloGc($campoOc, $clave);
            if ($archivo === []) continue;

            try {
                $ruta = guardarArchivoGc($archivo, (int)$datos['id'], 'OC');
                if ($ruta === '') continue;
                $pdfDeLaOc[claveCotizacionGc($datos['proveedor'], $datos['numero'])] = $ruta;
            } catch (Throwable $e) {
                $avisos[] = 'La compra se guardó, pero su orden de compra en PDF no: ' . $e->getMessage();
            }
        }
        if ($pdfDeLaOc !== []) {
            $ponerOc = $pdo->prepare("UPDATE compras_gestion
                                        SET archivo_oc = ?
                                      WHERE id = ? AND TRIM(COALESCE(archivo_oc,'')) = ''");
            foreach ($guardadas as $datos) {
                $idOc = (int)$datos['id'];
                $ruta = $pdfDeLaOc[claveCotizacionGc($datos['proveedor'], $datos['numero'])] ?? null;
                if ($idOc <= 0 || $ruta === null) continue;
                try {
                    $ponerOc->execute([$ruta, $idOc]);
                } catch (Throwable $e) {
                    $avisos[] = 'La orden de compra se subió, pero no se pudo colgar a la compra ' . $idOc . '.';
                }
            }
        }

        /* Y se le cuelga a cada compra de este envío que sea de esa cotización. */
        $pdfUsado = [];
        if ($pdfDeLaCotizacion !== []) {
            foreach ($guardadas as $datos) {
                $compraIdCot = (int)$datos['id'];
                $claveGrupo = claveCotizacionGc($datos['proveedor'], $datos['numero']);
                $pdf = $pdfDeLaCotizacion[$claveGrupo] ?? null;
                if ($compraIdCot <= 0 || $pdf === null) continue;

                try {
                    $yaTiene = null;
                    $hayElegida = false;
                    $ordenSiguiente = 0;
                    $stmtCots = $pdo->prepare("SELECT id, proveedor, archivo, elegida, orden
                                               FROM compras_gestion_cotizaciones WHERE compra_id = ?");
                    $stmtCots->execute([$compraIdCot]);
                    foreach ($stmtCots->fetchAll(PDO::FETCH_ASSOC) as $cot) {
                        if ((int)$cot['elegida'] === 1) $hayElegida = true;
                        $ordenSiguiente = max($ordenSiguiente, (int)$cot['orden'] + 1);
                        if ($yaTiene === null
                            && normalizarProductoGc((string)$cot['proveedor']) === normalizarProductoGc((string)$datos['proveedor'])) {
                            $yaTiene = $cot;
                        }
                    }

                    /* Ese proveedor ya tiene su PDF acá: no se toca. */
                    if ($yaTiene !== null && trim((string)$yaTiene['archivo']) !== '') continue;

                    if ($yaTiene !== null) {
                        $pdo->prepare("UPDATE compras_gestion_cotizaciones
                                          SET archivo = ?, archivo_nombre = ?,
                                              numero_cotizacion = COALESCE(NULLIF(numero_cotizacion, ''), ?),
                                              precio = CASE WHEN precio IS NULL THEN ? ELSE precio END
                                        WHERE id = ? AND compra_id = ?")
                            ->execute([$pdf['ruta'], $pdf['nombre'], $datos['numero'], $datos['precio'],
                                       (int)$yaTiene['id'], $compraIdCot]);
                    } else {
                        /* elegida solo si nadie más lo está: la base no admite dos
                           (UNIQUE compra_id + elegida) y el anexo manda en eso. */
                        $pdo->prepare("INSERT INTO compras_gestion_cotizaciones
                                          (compra_id, orden, proveedor, precio, numero_cotizacion,
                                           archivo, archivo_nombre, elegida)
                                       VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                            ->execute([$compraIdCot, $ordenSiguiente,
                                       ($datos['proveedor'] !== '' ? $datos['proveedor'] : 'Sin nombre'),
                                       $datos['precio'], $datos['numero'], $pdf['ruta'], $pdf['nombre'],
                                       $hayElegida ? 0 : 1]);
                    }
                    $pdfUsado[$claveGrupo] = true;
                } catch (Throwable $e) {
                    $avisos[] = 'La compra se guardó, pero su cotización en PDF no: ' . $e->getMessage();
                }
            }
        }

        /* Si el PDF no le sirvió a ninguna fila (todas tenían ya el suyo), se
           borra del disco: nunca quedó asociado a nada, así que no es un
           respaldo, es basura. Los que sí están guardados no se tocan. */
        foreach ($pdfDeLaCotizacion as $clave => $pdf) {
            if (empty($pdfUsado[$clave])) borrarArchivoGc($pdf['ruta']);
        }

        /* Bodega va después del commit y una compra a la vez: no se pueden
           anidar transacciones, y si bodega falla la compra ya quedó guardada
           con su aviso y su botón para reintentar. */
        foreach ($tocadas as $idTocado) {
            $r = sincronizarBodegaGc($pdo, $idTocado);
            if (!$r['ok'] || $r['mensaje'] !== '') $avisos[] = $r['mensaje'];
        }

        if ($creadas === 0 && $editadas === 0) {
            volverGc('nada');
        }
        /* Sin mensaje de "listo": lo guardado se ve en la grilla. Solo se avisa si
           bodega tuvo algo que decir. */
        volverGc('guardado', implode(' ', array_filter($avisos)), $idParaAnexo);
    }

    /* ------------------------------------------------ guardar el anexo */
    if ($accion === 'guardar_anexo') {
        /* Si el envío se pasó de post_max_size, PHP entrega $_POST y $_FILES
           vacíos sin ningún error: sin esta guardia el problema es imposible
           de diagnosticar ("apreté guardar y no pasó nada"). */
        if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            header('Location: gestion_compras.php?ok=error&m=' . rawurlencode(
                'El envío superó el máximo del servidor (' . ini_get('post_max_size') . ' en total). Sube los PDF por tandas.'));
            exit;
        }

        $compraId = (int)($_POST['compra_id'] ?? 0);
        $stmtC = $pdo->prepare("SELECT * FROM compras_gestion WHERE id = ? LIMIT 1");
        $stmtC->execute([$compraId]);
        $compra = $stmtC->fetch(PDO::FETCH_ASSOC);
        if (!$compra) {
            volverGc('error', 'Esa compra ya no existe.');
        }

        $ids = is_array($_POST['cot_id'] ?? null) ? $_POST['cot_id'] : [];
        $campoArchivos = $_FILES['cot_pdf'] ?? null;
        $elegidaClave = array_key_exists('cot_elegida', $_POST) ? (string)$_POST['cot_elegida'] : '';

        foreach (array_keys($ids) as $clave) {
            if (!isset($_POST['cot_proveedor'][$clave])) {
                volverGc('error', 'El envío del anexo llegó incompleto. Guarda menos filas de una vez.', $compraId);
            }
        }

        /* max_file_uploads también recorta en silencio. */
        $topeArchivos = (int)ini_get('max_file_uploads');
        if (is_array($campoArchivos) && is_array($campoArchivos['name'] ?? null)
            && $topeArchivos > 0 && count($campoArchivos['name']) > $topeArchivos) {
            volverGc('error', 'Demasiados archivos de una vez (el servidor acepta ' . $topeArchivos . '). Sube los PDF por tandas.', $compraId);
        }

        /* 1) Primero el disco: move_uploaded_file no se puede deshacer con un
              rollback, así que se sube y valida todo antes de tocar la base. */
        $subidos = [];
        $rutaOcNueva = '';
        $rutaFacturaNueva = '';
        try {
            foreach (array_keys($ids) as $clave) {
                $archivo = archivoDeArregloGc($campoArchivos, $clave);
                if ($archivo === []) continue;
                $slug = textoGc($_POST['cot_proveedor'][$clave] ?? '', 60);
                if ($slug === '') $slug = 'cotizacion';
                $ruta = guardarArchivoGc($archivo, $compraId, $slug);
                if ($ruta !== '') {
                    $subidos[$clave] = ['ruta' => $ruta, 'nombre' => textoGc($archivo['name'], 180)];
                }
            }
            /* La OC y la factura de la compra. */
            if (isset($_FILES['archivo_oc']) && is_array($_FILES['archivo_oc'])) {
                $rutaOcNueva = guardarArchivoGc($_FILES['archivo_oc'], $compraId, 'OC');
            }
            if (isset($_FILES['archivo_factura']) && is_array($_FILES['archivo_factura'])) {
                $rutaFacturaNueva = guardarArchivoGc($_FILES['archivo_factura'], $compraId, 'Factura');
            }
        } catch (Throwable $e) {
            foreach ($subidos as $s) borrarArchivoGc($s['ruta']);
            if ($rutaOcNueva !== '') borrarArchivoGc($rutaOcNueva);
            if ($rutaFacturaNueva !== '') borrarArchivoGc($rutaFacturaNueva);
            volverGc('error', $e->getMessage(), $compraId);
        }

        /* 2) Ahora la base.

              Los PDF que ya estaban guardados NO se borran nunca del disco: son
              el respaldo de la comparación. Si se reemplaza uno, el anterior
              queda ahí; si se quita una línea del anexo, su archivo también.
              Es la misma convención de compras.php con sus adjuntos. */
        try {
            $pdo->beginTransaction();

            /* El UNIQUE (compra_id, elegida) no admite dos elegidas: hay que
               apagarlas antes de marcar la nueva. */
            $pdo->prepare("UPDATE compras_gestion_cotizaciones SET elegida = NULL WHERE compra_id = ?")
                ->execute([$compraId]);

            $elegidaId = 0;
            $datosElegida = null;
            $orden = 0;

            foreach ($ids as $clave => $idCrudo) {
                $id        = (int)$idCrudo;
                $proveedor = textoGc($_POST['cot_proveedor'][$clave] ?? '', 180);
                $precio    = montoGc($_POST['cot_precio'][$clave] ?? '');
                $numero    = textoGc($_POST['cot_numero'][$clave] ?? '', 60);
                $borrarFila = !empty($_POST['cot_borrar'][$clave]);

                if ($borrarFila) {
                    if ($id > 0) {
                        /* Se quita la línea del anexo, pero su PDF queda en disco. */
                        $pdo->prepare("DELETE FROM compras_gestion_cotizaciones WHERE id = ? AND compra_id = ?")
                            ->execute([$id, $compraId]);
                    }
                    /* Si además subió un archivo para la fila que borró, ese sí se
                       descarta: nunca llegó a quedar asociado a nada. */
                    if (isset($subidos[$clave])) {
                        borrarArchivoGc($subidos[$clave]['ruta']);
                        unset($subidos[$clave]);
                    }
                    continue;
                }

                /* Fila nueva sin nada escrito: se ignora. */
                if ($id === 0 && $proveedor === '' && !isset($subidos[$clave]) && $precio === null) {
                    continue;
                }
                if ($proveedor === '') {
                    throw new RuntimeException('Cada línea del anexo necesita el nombre del proveedor.');
                }

                if ($id > 0) {
                    $stmtA = $pdo->prepare("SELECT archivo, archivo_nombre FROM compras_gestion_cotizaciones
                                            WHERE id = ? AND compra_id = ? LIMIT 1");
                    $stmtA->execute([$id, $compraId]);
                    $actual = $stmtA->fetch(PDO::FETCH_ASSOC);
                    if (!$actual) {
                        throw new RuntimeException('Una de las líneas del anexo ya no existe. Vuelve a abrirlo.');
                    }
                    $ruta   = (string)($actual['archivo'] ?? '');
                    $nombre = (string)($actual['archivo_nombre'] ?? '');
                    /* Solo se reemplaza si subió uno nuevo; el anterior no se borra. */
                    if (isset($subidos[$clave])) {
                        $ruta = $subidos[$clave]['ruta'];
                        $nombre = $subidos[$clave]['nombre'];
                    }
                    $pdo->prepare("UPDATE compras_gestion_cotizaciones
                                      SET proveedor = ?, precio = ?, numero_cotizacion = ?,
                                          archivo = ?, archivo_nombre = ?, orden = ?
                                    WHERE id = ? AND compra_id = ?")
                        ->execute([$proveedor, $precio, $numero, ($ruta !== '' ? $ruta : null),
                                   ($nombre !== '' ? $nombre : null), $orden, $id, $compraId]);
                } else {
                    $ruta   = $subidos[$clave]['ruta'] ?? '';
                    $nombre = $subidos[$clave]['nombre'] ?? '';
                    $pdo->prepare("INSERT INTO compras_gestion_cotizaciones
                                      (compra_id, orden, proveedor, precio, numero_cotizacion, archivo, archivo_nombre)
                                   VALUES (?, ?, ?, ?, ?, ?, ?)")
                        ->execute([$compraId, $orden, $proveedor, $precio, $numero,
                                   ($ruta !== '' ? $ruta : null), ($nombre !== '' ? $nombre : null)]);
                    $id = (int)$pdo->lastInsertId();
                }
                $orden++;

                if ($elegidaClave !== '' && (string)$clave === $elegidaClave) {
                    $elegidaId = $id;
                    $datosElegida = ['proveedor' => $proveedor, 'numero' => $numero, 'precio' => $precio];
                }
            }

            if ($elegidaId > 0) {
                $pdo->prepare("UPDATE compras_gestion_cotizaciones SET elegida = 1 WHERE id = ? AND compra_id = ?")
                    ->execute([$elegidaId, $compraId]);
                /* La elegida baja sus datos a la fila de la compra. Es el único
                   punto donde se escribe ese espejo, y siempre en este sentido. */
                $pdo->prepare("UPDATE compras_gestion
                                  SET proveedor = ?, numero_cotizacion = ?,
                                      precio_neto = COALESCE(?, precio_neto)
                                WHERE id = ?")
                    ->execute([$datosElegida['proveedor'], $datosElegida['numero'],
                               $datosElegida['precio'], $compraId]);
            }

            /* El motivo de la decisión y los adjuntos. De la OC y la factura solo
               se guarda el archivo (sin número), y solo se reemplaza si se subió
               uno nuevo: el anterior no se borra. */
            $pdo->prepare("UPDATE compras_gestion
                              SET motivo_eleccion = ?,
                                  archivo_oc = CASE WHEN ? <> '' THEN ? ELSE archivo_oc END,
                                  archivo_factura = CASE WHEN ? <> '' THEN ? ELSE archivo_factura END
                            WHERE id = ?")
                ->execute([
                    textoGc($_POST['motivo_eleccion'] ?? '', 1000),
                    $rutaOcNueva, $rutaOcNueva,
                    $rutaFacturaNueva, $rutaFacturaNueva,
                    $compraId,
                ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            foreach ($subidos as $s) borrarArchivoGc($s['ruta']);
            if ($rutaOcNueva !== '') borrarArchivoGc($rutaOcNueva);
            if ($rutaFacturaNueva !== '') borrarArchivoGc($rutaFacturaNueva);
            volverGc('error', $e->getMessage(), $compraId);
        }

        /* El precio de la elegida pudo cambiar: bodega se vuelve a cuadrar.
           Es idempotente, así que no suma de nuevo. */
        $avisoBodega = sincronizarBodegaGc($pdo, $compraId);
        /* Se vuelve con el anexo CERRADO: que la ventana se cierre es la señal de
           que quedó guardado. Si hubo error, en cambio, el anexo se reabre para no
           perder lo escrito (por eso los volverGc de arriba sí llevan el id). */
        volverGc('guardado', $avisoBodega['mensaje']);
    }

    /* ------------------------------------------------ eliminar una compra */
    if ($accion === 'eliminar_compra') {
        $id = (int)($_POST['id'] ?? 0);
        $stmtC = $pdo->prepare("SELECT producto, proveedor, fecha FROM compras_gestion WHERE id = ? LIMIT 1");
        $stmtC->execute([$id]);
        $compra = $stmtC->fetch(PDO::FETCH_ASSOC);
        if (!$compra) {
            volverGc('error', 'Esa compra ya no existe.');
        }

        /* Primero se devuelve el stock y recién después se manda a la papelera.
           En ese orden el respaldo queda con los contadores en cero, así que si
           se recupera vuelve marcada como pendiente de bodega y no puede
           contar stock que ya se devolvió. */
        $rev = revertirBodegaGc($pdo, $id);
        if (!$rev['ok']) {
            volverGc('error', 'No se eliminó: ' . $rev['mensaje']);
        }

        $etiqueta = 'Compra: ' . trim((string)$compra['producto']);
        if (trim((string)$compra['proveedor']) !== '') $etiqueta .= ' · ' . $compra['proveedor'];
        $fechaEtq = fechaGc((string)$compra['fecha']);
        if ($fechaEtq !== '') $etiqueta .= ' · ' . $fechaEtq;

        /* Los PDF se dejan en disco: si la compra se recupera, siguen ahí.
           Misma convención que compras.php. */
        $fue = enviarAPapelera($pdo, 'gestion_compras', 'compras_gestion', $id,
            textoGc($etiqueta, 200), '',
            [['tabla' => 'compras_gestion_cotizaciones', 'columna' => 'compra_id']]);

        if (!$fue) {
            volverGc('error', 'No se pudo mandar la compra a la papelera.');
        }
        /* Sin mensaje: la fila desaparece de la grilla y eso ya lo dice. Solo se
           avisa si el stock de bodega quedó descuadrado. */
        volverGc('guardado', $rev['mensaje']);
    }

    /* ------------------------------------------------ reintentar bodega */
    if ($accion === 'recargar_bodega') {
        $id = (int)($_POST['id'] ?? 0);
        $r = sincronizarBodegaGc($pdo, $id);
        volverGc($r['ok'] ? 'guardado' : 'error', $r['mensaje']);
    }

    volverGc('nada');
}

// ==========================================================================
// MENSAJES Y FILTROS
// ==========================================================================
/*
   Los avisos de "listo", "guardado" y "eliminado" no se muestran: lo que pasó se
   ve en la grilla. Arriba solo aparece algo cuando hay un problema o cuando el
   stock de bodega quedó descuadrado, que sí hay que leer.
*/
$okFlag = trim((string)($_GET['ok'] ?? ''));
$textoUrl = trim((string)($_GET['m'] ?? ''));
if ($okFlag === 'error') {
    $mensaje = $textoUrl !== '' ? $textoUrl : 'No se pudo completar la acción.';
    $tipoMensaje = 'bad';
} elseif ($okFlag === 'aviso' && $textoUrl !== '') {
    $mensaje = $textoUrl;
    $tipoMensaje = 'warn';
}
/* Cualquier otro flag (guardado, nada) no muestra nada, aunque traiga texto. */

$q     = textoGc($_GET['q'] ?? '', 120);
$desde = fechaInputGc($_GET['desde'] ?? '');
$hasta = fechaInputGc($_GET['hasta'] ?? '');
$anexoAbrir = (int)($_GET['anexo'] ?? 0);

$where = [];
$params = [];
if ($q !== '') {
    $where[] = "(producto LIKE ? OR proveedor LIKE ? OR usuario LIKE ?
                 OR numero_cotizacion LIKE ? OR categoria LIKE ?)";
    $comodin = '%' . $q . '%';
    array_push($params, $comodin, $comodin, $comodin, $comodin, $comodin);
}
if ($desde !== '') { $where[] = "fecha >= ?"; $params[] = $desde; }
if ($hasta !== '') { $where[] = "fecha <= ?"; $params[] = $hasta; }
$sqlWhere = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

$compras = [];
try {
    $stmt = $pdo->prepare("SELECT * FROM compras_gestion" . $sqlWhere . " ORDER BY fecha DESC, id DESC");
    $stmt->execute($params);
    $compras = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $mensaje = 'No se pudo leer el listado: ' . $e->getMessage();
    $tipoMensaje = 'bad';
}

/* Los anexos de las compras visibles, en una sola consulta, para que el modal
   abra sin pedir nada al servidor. */
$anexos = [];
try {
    $anexos = anexosDeCompras($pdo, array_column($compras, 'id'));
} catch (Throwable $e) {
    $anexos = [];
}

/* Las carpetas de compras: el respaldo de COMPRAS FINALIZADAS. */
$carpetas = [];
try {
    asegurarTablasCarpetas($pdo);
    $carpetas = listarCarpetas($pdo);
} catch (Throwable $e) {
    $carpetas = [];
}

$puedeEditar = function_exists('esAdmin') ? esAdmin() : false;

/*
   LOS ESTADOS DE UNA COMPRA, CON EL NOMBRE QUE SE VE EN PANTALLA
   La clave es lo que guarda la base (tablero_lib.php) y el texto es lo que lee
   la persona. Está en un solo lugar para que el botón, la lista que se abre y el
   desplegable escondido digan siempre lo mismo.
*/
function estadosCompraTablero(): array
{
    return [
        'por_hacer'    => 'Por comprar',
        'en_curso'     => 'Cotizando',
        'orden_compra' => 'Orden solicitada',
        'listo'        => 'Comprada con OC',
        'cancelado'    => 'Cancelada',
    ];
}

/* Lo que falta comprar, para el tablero que abre el botón de la cabecera. */
$compras_tablero = tableroCargarFilas($pdo, 'compra');
$compras_pendientes = tableroPendientes($compras_tablero);

/*
   Los proveedores que ya se han usado. Sirven para reconocer al proveedor por el
   nombre del archivo cuando el PDF no lo dice: hay cotizaciones donde el nombre
   está solamente en el logo, que es una imagen y no tiene texto que leer.
   Se usa la escritura que ya está guardada, para no terminar con el mismo
   proveedor escrito de tres maneras.
*/
/*
   La gente del maestro de usuarios, para poder buscarla al escribir el usuario
   final. Se registra por nombre (así lo lleva el resto del sistema: ninguna tabla
   apunta a usuarios con clave foránea, todas guardan el nombre). Solo los activos,
   con el mismo criterio que usa usuarios.php.
*/
$gentePorNombre = [];
try {
    $gentePorNombre = $pdo->query("
        SELECT nombre, COALESCE(NULLIF(TRIM(area), ''), '') AS area
        FROM usuarios
        WHERE nombre IS NOT NULL AND TRIM(nombre) <> ''
          AND (bloqueado IS NULL OR TRIM(bloqueado) = ''
               OR LOWER(TRIM(bloqueado)) IN ('no', '0', 'activo'))
        ORDER BY nombre ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $gentePorNombre = [];
}

$proveedoresConocidos = [];
try {
    $filasProv = $pdo->query("SELECT proveedor FROM compras_gestion WHERE proveedor <> ''
                              UNION SELECT proveedor FROM compras_gestion_cotizaciones WHERE proveedor <> ''")
                     ->fetchAll(PDO::FETCH_COLUMN);
    $vistos = [];
    foreach ($filasProv as $nombre) {
        $clave = normalizarProductoGc((string)$nombre);
        /* Con dos letras no se puede reconocer nada sin equivocarse. */
        if ($clave === '' || strlen($clave) < 4 || isset($vistos[$clave])) continue;
        $vistos[$clave] = true;
        $proveedoresConocidos[] = (string)$nombre;
    }
} catch (Throwable $e) {
    $proveedoresConocidos = [];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Gestión de compras - Soporte IT</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/estilos.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root { --yellow:#ffc107; --black:#111; --bg:#f4f5f7; --line:#e5e7eb; --green:#16a34a; --red:#dc3545; --blue:#1f5fa8; }
        * { box-sizing: border-box; }
        body { margin:0; background:var(--bg); color:#111; font-family:Arial,Helvetica,sans-serif; display:block; height:auto; overflow:auto; }
        /* La tarjeta ocupa el alto de la ventana y el listado crece dentro: así el
           bloque de guardar queda abajo y no pegado a la última fila. */
        .main-content { min-height:100vh; display:flex; flex-direction:column; }
        .content { flex:1 1 auto; display:flex; flex-direction:column; min-height:0; padding:18px 22px 22px; }

        .maestro { background:#fff; border:1px solid var(--line); border-radius:8px; box-shadow:0 6px 18px rgba(0,0,0,.04); overflow:hidden; margin-bottom:18px; }
        .maestro.gc-principal { flex:1 1 auto; display:flex; flex-direction:column; min-height:0; margin-bottom:0; }
        .maestro.gc-principal .table-wrap { flex:1 1 auto; overflow:auto; }
        .maestro.gc-principal .gc-pie-grilla { flex:0 0 auto; }
        /* Solo el formulario de la grilla, por su id: con el selector "form" a secas
           también se estiraba el del buscador y la caja quedaba corrida al centro. */
        .maestro.gc-principal #formGrilla { display:flex; flex-direction:column; min-height:0; flex:1 1 auto; }
        .maestro-head { min-height:62px; background:#111; border-top:5px solid var(--yellow); color:#fff; display:flex; align-items:center; justify-content:space-between; gap:14px; padding:12px 18px; flex-wrap:wrap; }
        .maestro-title { margin:0; font-size:15px; font-weight:900; text-transform:uppercase; letter-spacing:.4px; display:flex; align-items:center; gap:10px; }
        .maestro-title i { color:var(--yellow); }
        .maestro-title .sub { display:block; margin-top:3px; font-size:11px; font-weight:700; color:#cbd5e1; text-transform:none; letter-spacing:0; }
        .maestro-body { padding:16px 18px; }

        .btn { height:38px; border:0; border-radius:8px; padding:0 14px; font-family:inherit; font-size:11px; font-weight:900; text-transform:uppercase; letter-spacing:.3px; display:inline-flex; align-items:center; justify-content:center; gap:8px; cursor:pointer; text-decoration:none; white-space:nowrap; }
        .btn.yellow { background:var(--yellow); color:#111; }
        .btn.dark { background:#1f2937; color:#fff; }
        .btn.green { background:var(--green); color:#fff; }
        .btn.red { background:var(--red); color:#fff; }
        .btn.gray { background:#eef1f6; color:#374151; border:1px solid var(--line); }
        .btn.sm { height:30px; padding:0 10px; font-size:10px; }
        .btn:hover { filter:brightness(.94); }
        .btn:disabled { opacity:.5; cursor:not-allowed; filter:none; }

        .alerta { margin:0 0 16px; background:#fff; border:1px solid #d1fae5; border-left:6px solid var(--green); border-radius:8px; padding:12px 15px; font-weight:900; color:#065f46; }
        .alerta.bad { border-color:#fecaca; border-left-color:var(--red); color:#991b1b; }
        .alerta.warn { border-color:#fde68a; border-left-color:var(--yellow); color:#6b4b00; }

        /* El buscador va chico, a la izquierda de la barra negra. La lupa es un
           hijo más de la caja, no un elemento posicionado encima: así queda
           siempre dentro del campo y no se corre al cambiar el ancho. */
        /* flex:0 0 auto y margin-right:auto: si no, el formulario se estira con el
           espacio libre de la barra y la caja termina corrida al centro. */
        .gc-buscador { display:flex; align-items:center; justify-content:flex-start;
                       flex:0 0 auto; margin:0 auto 0 0; }
        .gc-buscador-caja {
            display:inline-flex; align-items:center; gap:7px; height:30px; padding:0 11px;
            background:#1b1b1b; border:1px solid var(--yellow); border-radius:7px;
        }
        .gc-buscador-caja:focus-within { box-shadow:0 0 0 3px rgba(255,193,7,.22); }
        .gc-buscador-caja i { flex:0 0 auto; font-size:11px; color:var(--yellow); }
        .gc-buscador input {
            width:230px; height:100%; padding:0; border:0; background:transparent; outline:none;
            font-family:inherit; font-size:12px; font-weight:700; color:#fff;
        }
        .gc-buscador input::placeholder { color:#9aa3ad; font-weight:700; }
        .gc-buscador input::-webkit-search-cancel-button { filter:invert(.6); }
        .gc-buscador-limpiar { flex:0 0 auto; color:#9aa3ad; font-size:16px; text-decoration:none; line-height:1; }
        .gc-buscador-limpiar:hover { color:var(--yellow); }

        /* El nombre del módulo y el botón de agregar, juntos a la derecha. */
        .gc-head-derecha { display:flex; align-items:center; gap:14px; flex:0 0 auto; flex-wrap:wrap; }

        @media (max-width:820px) { .gc-buscador input { width:150px; } }

        /* La grilla, con las mismas medidas de la planilla de usuarios.php:
           fila de una línea, densa, sin tarjetas ni segundas líneas. */
        .table-wrap { overflow-x:auto; }
        /* Reparto automático: las columnas de datos cortos llevan su ancho en px y
           el espacio que sobra se divide entre las tres de texto (proveedor,
           detalle y usuario), en vez de acumularse todo en el detalle. */
        table.gc-tabla { width:100%; border-collapse:collapse; font-size:12px; }
        .gc-tabla thead th {
            position:sticky; top:0; z-index:5; height:30px; padding:4px 8px;
            background:#111; color:#fff; font-size:10px; font-weight:900;
            text-transform:uppercase; letter-spacing:.3px; text-align:left;
            border:1px solid #2b2b2b; white-space:nowrap;
        }
        .gc-tabla tbody td {
            height:26px; padding:3px 8px; border:1px solid #e3e6ea; vertical-align:middle;
            font-size:12px; font-weight:700; color:#1f2937; line-height:1.2;
            white-space:nowrap; overflow:hidden; text-overflow:ellipsis;
        }
        .gc-tabla tbody tr:nth-child(even) { background:#fafbfc; }
        .gc-tabla tbody tr:hover { background:#fff8e1; }
        .gc-tabla tbody tr.gc-editando, .gc-tabla tbody tr.gc-editando:hover { background:#fffdf3; }
        .gc-tabla tbody td b { font-weight:900; color:#111; }
        .gc-tabla .der { text-align:right; }
        .gc-tabla .cen { text-align:center; }
        .gc-tabla .col-num { width:40px; color:#9aa3ad; font-weight:700; text-align:right; }
        .gc-num { font-variant-numeric:tabular-nums; }
        .vacio { color:#c4cad1; font-weight:700; }
        /* El estado del inventario, en la misma línea: un ícono y nada más. */
        .gc-bod { font-size:10px; margin-left:5px; }
        .gc-bod.si { color:var(--green); }
        .gc-bod.no { color:#d1d5db; }
        .gc-bod.mal { color:var(--red); }
        /* Los campos entran en el alto de la fila. */
        .gc-tabla .form-control { height:22px; font-size:11.5px; padding:0 5px; border-radius:4px; }
        .gc-tabla input.gc-cant { width:52px; text-align:right; }
        .gc-tabla input.gc-precio { width:86px; text-align:right; }
        .gc-tabla input.gc-fecha-in { width:100px; }
        .gc-tabla input.gc-categoria { width:92px; }
        /* El botón de su columna dice lo que hace con palabras: un ícono suelto no
           se entiende. */
        .gc-leer-cot {
            height:22px; display:inline-flex; align-items:center; gap:4px;
            padding:0 7px; border:1px solid var(--yellow); border-radius:4px;
            background:var(--yellow); color:#111; cursor:pointer;
            font-size:9.5px; font-weight:900; text-transform:uppercase; letter-spacing:.2px; white-space:nowrap;
        }
        .gc-leer-cot:hover { background:#ffe07a; }
        .gc-leer-cot input { display:none; }
        .gc-leer-cot.leyendo { background:#111; border-color:#111; color:var(--yellow); cursor:progress; }
        /* Ya está elegido: se ve que quedó cargado y que se va a guardar. */
        .gc-leer-cot.gc-cot-lista { background:#e8f7ee; border-color:var(--green); color:#147a35; }
        .gc-leer-cot.gc-cot-lista:hover { background:#d7f0e0; }
        /* La columna para subir el PDF sale solo mientras hay una fila abierta:
           con todo guardado no tiene nada que mostrar y estorba. */
        .gc-col-cot { display:none; }
        .gc-tabla.gc-abierta .gc-col-cot { display:table-cell; }
        /* El buscador de personas del campo "usuario final": lista flotante debajo
           de la casilla, sin agrandar la fila. */
        .gc-busca-gente {
            position:fixed; z-index:3400; display:none; min-width:240px; max-width:340px;
            max-height:214px; overflow-y:auto; background:#fff; border:1px solid #cfd6de;
            border-radius:7px; box-shadow:0 12px 30px rgba(0,0,0,.18); padding:4px;
        }
        .gc-busca-gente.abierto { display:block; }
        .gc-busca-gente button {
            display:block; width:100%; text-align:left; border:0; background:none; cursor:pointer;
            padding:5px 8px; border-radius:5px; font-family:inherit; font-size:11.5px; color:#1f2937;
        }
        .gc-busca-gente button:hover, .gc-busca-gente button.marcado { background:#fff8e1; }
        .gc-busca-gente button b { font-weight:900; }
        .gc-busca-gente button small { display:block; color:#6b7280; font-size:10px; font-weight:700; }
        .gc-busca-gente .gc-busca-nada { padding:7px 8px; font-size:11px; color:#6b7280; font-weight:700; }

        /* =========================================================
           A QUIÉN VA: UNA ETIQUETA POR PERSONA
           Una compra de 4 equipos puede ser para 4 personas. Cada una queda como
           etiqueta con su ✕, así no hay que saber que antes se separaban con coma.
           ========================================================= */
        .gc-chips {
            display:flex; flex-wrap:wrap; align-items:center; gap:4px;
            min-height:32px; padding:3px 5px; border:1px solid #d1d5db; border-radius:7px;
            background:#fff; cursor:text;
        }
        .gc-chips:focus-within { border-color:#ffc107; box-shadow:0 0 0 3px rgba(255,193,7,.16); }
        .gc-chip {
            display:inline-flex; align-items:center; gap:4px; max-width:100%;
            background:#111; color:#fff; border-radius:999px; padding:2px 3px 2px 8px;
            font-size:11px; font-weight:800; line-height:1.4;
        }
        /* El color va explícito: la página ya tiene una regla para <b> en las celdas
           que lo deja negro, y sobre el fondo negro de la etiqueta no se leía nada. */
        .gc-chip b {
            color:#fff !important; font-weight:800; white-space:nowrap;
            overflow:hidden; text-overflow:ellipsis; max-width:150px;
        }
        .gc-chip button {
            border:0; background:#2b2b2b; color:#fff; cursor:pointer; border-radius:999px;
            width:16px; height:16px; line-height:1; font-size:12px; padding:0;
            display:inline-flex; align-items:center; justify-content:center; flex:0 0 auto;
        }
        .gc-chip button:hover { background:#dc3545; }
        .gc-chips-busca {
            flex:1 1 90px; min-width:90px; border:0; outline:none; background:none;
            font-family:inherit; font-size:12px; font-weight:700; color:#111; padding:3px 2px;
        }
        .gc-chips-busca::placeholder { color:#9aa3ad; font-weight:700; }
        /* Cuántas personas van. Solo el número, y solo cuando son varias: nada de
           avisos ni de colores de alerta, porque no hay una cantidad obligatoria. */
        .gc-chips-cuenta {
            flex:0 0 auto; min-width:16px; height:16px; border-radius:999px;
            display:inline-flex; align-items:center; justify-content:center;
            background:#eef2f7; color:#475569; font-size:9.5px; font-weight:900; white-space:nowrap;
        }
        .gc-chips-cuenta:empty { display:none; }

        /* Las mismas personas en el listado, cuando la fila no se está editando. */
        .gc-quienes { display:inline-flex; flex-wrap:wrap; align-items:center; gap:3px; }
        .gc-quien {
            display:inline-block; background:#f1f5f9; color:#1f2937; border:1px solid #e2e8f0;
            border-radius:999px; padding:1px 8px; font-size:11px; font-weight:800; white-space:nowrap;
        }
        .gc-quienes-n {
            display:inline-flex; align-items:center; justify-content:center; min-width:16px; height:16px;
            background:#ffc107; color:#111; border-radius:999px; font-size:9.5px; font-weight:900; cursor:help;
        }

        /* Cuando el PDF llenó todo lo demás, el usuario final es lo único que
           queda: late hasta que se escribe, para no pasarlo de largo. */
        @keyframes gcLatido {
            0%, 100% { background:#fff; border-color:#cfd4da; box-shadow:none; }
            50%      { background:#fff8e1; border-color:var(--yellow); box-shadow:0 0 0 3px rgba(255,193,7,.35); }
        }
        .gc-tabla .form-control.gc-falta { animation:gcLatido 1.1s ease-in-out infinite; }
        .gc-tabla .form-control.gc-falta::placeholder { color:#8b6510; opacity:.9; }
        /* El detalle usa todo el espacio que sobra. Solo si la tabla no alcanza a
           entrar (pantalla angosta con una fila abierta, que es más ancha por el
           botón "Cotización") se le pone tope y se recorta con puntitos; el texto
           completo sigue saliendo en el globito de la celda. */
        .gc-prod-txt { display:inline-block; max-width:100%; overflow:hidden; text-overflow:ellipsis; vertical-align:bottom; }
        .gc-tabla.gc-detalle-corto .gc-prod-txt { max-width:360px; }
        /* Lo que se leyó del PDF se avisa abajo, sin mover la grilla. */
        .gc-cot-aviso {
            position:fixed; left:50%; bottom:18px; transform:translateX(-50%);
            max-width:min(620px,92vw); z-index:3200; display:none; gap:9px; align-items:flex-start;
            background:#111; color:#fff; border-left:4px solid var(--yellow);
            border-radius:7px; padding:10px 14px; font-size:11.5px; font-weight:700; line-height:1.45;
            box-shadow:0 10px 28px rgba(0,0,0,.32);
        }
        .gc-cot-aviso.visible { display:flex; }
        .gc-cot-aviso.mal { border-left-color:var(--red); }
        .gc-cot-aviso i { margin-top:1px; }
        .gc-cot-aviso button { margin-left:auto; border:0; background:none; color:#9ca3af; cursor:pointer; font-size:13px; padding:0 0 0 6px; }
        .gc-cot-aviso button:hover { color:#fff; }
        .gc-acciones { display:flex; gap:4px; justify-content:flex-end; align-items:center; }
        .gc-acciones .btn.sm { height:22px; padding:0 7px; font-size:9.5px; border-radius:5px; }
        .gc-vacio { padding:34px 24px; text-align:center; color:#6b7280; font-weight:900; }

        .badge { display:inline-flex; align-items:center; gap:4px; border-radius:999px; padding:2px 7px; font-size:9px; font-weight:900; text-transform:uppercase; white-space:nowrap; }
        .badge.ok { background:#e8f7ee; color:#147a35; }
        .badge.pend { background:#fff3cd; color:#8a6500; }
        .badge.no { background:#eef1f6; color:#6b7280; }
        .badge.mal { background:#fdecef; color:#b82130; }

        /* Los papeles de la compra, en la celda del listado: se ve de un vistazo
           lo que hay guardado y lo que falta, sin abrir nada. */
        .gc-papeles { display:inline-flex; align-items:center; gap:3px; height:22px; padding:0 5px; border:1px solid #cfd6de; border-radius:5px; background:#fff; cursor:pointer; font-family:inherit; }
        .gc-papeles:hover { border-color:var(--yellow); background:#fffdf3; }
        .gc-papeles.tiene { border-color:#bfdbfe; background:#eff6ff; }
        .gc-papeles:hover.tiene { border-color:var(--yellow); background:#fffdf3; }
        .gc-papel { display:inline-flex; align-items:center; gap:2px; border-radius:4px; padding:1px 4px; font-size:9px; font-weight:900; line-height:1.4; }
        .gc-papel.si { background:#dbeafe; color:#1d4ed8; }
        .gc-papel.no { background:#f1f3f6; color:#b6bec8; }
        .gc-papel i { font-size:9px; }
        .gc-anexo-btn { display:inline-flex; align-items:center; gap:4px; height:22px; padding:0 8px; border:1px solid #cfd6de; border-radius:5px; background:#fff; color:#374151; font-family:inherit; font-size:10px; font-weight:900; cursor:pointer; }
        .gc-anexo-btn:hover:not(:disabled) { border-color:var(--yellow); background:#fffdf3; color:#111; }
        .gc-anexo-btn.tiene { border-color:#bfdbfe; background:#eff6ff; color:#1d4ed8; }
        .gc-anexo-btn:disabled { opacity:.45; cursor:not-allowed; }
        .gc-quitar-fila { width:22px; height:22px; border:0; border-radius:5px; background:#fee2e2; color:#dc2626; cursor:pointer; display:inline-flex; align-items:center; justify-content:center; font-size:10px; }
        .gc-quitar-fila:hover { background:#dc2626; color:#fff; }

        /* =========================================================
   REGISTRAR UNA COMPRA, PASO A PASO
   ========================================================= */
.gc-agregar-rapido{
    flex:0 0 auto;height:34px;border:1px solid #d5dae1;border-radius:8px;
    background:#fff;color:#5b6675;font-family:inherit;font-size:11px;font-weight:900;
    text-transform:uppercase;letter-spacing:.3px;padding:0 12px;cursor:pointer;
    display:inline-flex;align-items:center;gap:7px;margin-left:8px;
}
.gc-agregar-rapido:hover{background:#f4f6f8;color:#111}

/* El buscador de papeles. */
.gc-papeles-tipos{display:flex;flex-wrap:wrap;gap:6px;margin:10px 0 0}
.gc-papeles-tipos button{
    border:1px solid #d5dae1;border-radius:999px;background:#fff;color:#5b6675;
    font-family:inherit;font-size:11px;font-weight:900;padding:5px 12px;cursor:pointer;
}
.gc-papeles-tipos button:hover{background:#f4f6f8;color:#111}
.gc-papeles-tipos button.activo{background:#111;border-color:#111;color:var(--yellow,#ffc107)}

.gc-tabla-papeles{width:100%;border-collapse:collapse;font-size:12px}
.gc-tabla-papeles th{
    text-align:left;font-size:9.5px;font-weight:900;text-transform:uppercase;letter-spacing:.4px;
    color:#6b7280;padding:6px 8px;border-bottom:1px solid #e5e7eb;position:sticky;top:0;background:#fff;
}
.gc-tabla-papeles td{padding:7px 8px;border-bottom:1px solid #f1f3f6;vertical-align:top}
.gc-tabla-papeles tr.abrible{cursor:pointer}
.gc-tabla-papeles tr.abrible:hover td{background:#fffdf3}
.gc-tipo-papel{
    display:inline-flex;align-items:center;gap:4px;border-radius:999px;padding:2px 8px;
    font-size:9.5px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;white-space:nowrap;
}
.gc-tipo-papel.cot{background:#eef1f6;color:#5b6675}
.gc-tipo-papel.elegida{background:#e8f7ee;color:#147a35}
.gc-tipo-papel.oc{background:#eff6ff;color:#1d4ed8}
.gc-tipo-papel.fac{background:#fff3cd;color:#8a6500}
/* ---------- Las dos vistas de la página ---------- */
.gc-principal[data-vista="carpetas"] .solo-tabla{display:none!important}
.gc-principal[data-vista="tabla"] .solo-carpetas{display:none!important}
.gc-vistas{display:inline-flex;border:1px solid #3a3a3a;border-radius:7px;overflow:hidden;height:31px;flex:0 0 auto}
.gc-vistas button{
    border:0;background:#1a1a1a;color:#cfd3d8;font-family:inherit;font-size:10px;font-weight:900;
    text-transform:uppercase;letter-spacing:.2px;padding:0 13px;display:inline-flex;align-items:center;gap:7px;cursor:pointer;
}
.gc-vistas button + button{border-left:1px solid #3a3a3a}
.gc-vistas button:hover{color:#fff}
.gc-vistas button.activa{background:var(--yellow,#ffc107);color:#111}

/* ---------- El explorador de carpetas ---------- */
/* "hidden" tiene que ganarle a los display:flex de abajo (la barra de avance y
   los filtros se veían vacíos estando escondidos). */
.gc-exp [hidden]{display:none!important}
.gc-exp{padding:16px 18px 24px;min-height:380px;background:#fff;border-radius:0 0 12px 12px;transition:background .15s}
.gc-exp.encima{background:#fffdf3;outline:3px dashed var(--yellow,#ffc107);outline-offset:-8px}
.gc-exp-barra{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:14px;min-height:31px}
.gc-exp-ruta{display:flex;align-items:center;gap:8px;font-size:15px;font-weight:900;color:#111}
.gc-exp-ruta > i{color:#c9a227}
.gc-exp-volver{border:1px solid #d7dee6;background:#fff;border-radius:6px;height:29px;padding:0 11px;font-family:inherit;
    font-size:10.5px;font-weight:900;text-transform:uppercase;cursor:pointer;display:inline-flex;align-items:center;gap:6px;color:#111}
.gc-exp-volver:hover{border-color:var(--yellow,#ffc107);background:#fffdf3}
.gc-exp-sep{color:#b6bec8}
.gc-exp-filtros{display:flex;gap:6px}
.gc-exp-filtros button{border:1px solid #d7dee6;background:#fff;color:#5b6675;border-radius:999px;height:27px;padding:0 12px;
    font-family:inherit;font-size:10.5px;font-weight:900;cursor:pointer}
.gc-exp-filtros button:hover{color:#111}
.gc-exp-filtros button.activo{background:#111;border-color:#111;color:var(--yellow,#ffc107)}
.gc-exp-cuenta{margin-left:auto;font-size:11px;font-weight:800;color:#5b6675}
.gc-exp-tiles{display:grid;grid-template-columns:repeat(auto-fill,minmax(136px,1fr));gap:8px}
.gc-exp-tile{
    display:flex;flex-direction:column;align-items:center;text-align:center;gap:3px;padding:12px 8px 10px;
    border:1px solid transparent;border-radius:10px;background:#fff;cursor:pointer;font-family:inherit;min-width:0;
}
.gc-exp-tile:hover,.gc-exp-tile:focus-visible{background:#fffbea;border-color:#ffe08a;outline:none}
.gc-exp-tile > i{font-size:56px;color:var(--yellow,#ffc107);line-height:1;margin-bottom:4px;filter:drop-shadow(0 2px 0 #d9a406)}
.gc-exp-tile .nombre{font-size:12px;font-weight:800;color:#111;line-height:1.25;max-width:100%;
    display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;word-break:break-word}
.gc-exp-tile .quien{font-size:10.5px;font-weight:700;color:#5b6675;max-width:100%;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.gc-exp-tile .quien i{font-size:9px;margin-right:2px}
.gc-exp-tile .quien.sin{color:#8a6100;background:#fff4d6;border-radius:999px;padding:1px 8px;font-size:9px;font-weight:900;
    text-transform:uppercase;letter-spacing:.3px}
.gc-exp-tile .cuantos{font-size:10px;color:#9aa3ad;font-weight:700}
.gc-exp-tile .monto{font-size:10.5px;font-weight:900;color:#15803d}
/* La caja "Compra" dentro de la carpeta: fecha, proveedor y monto. */
.gc-val{border:1px solid #e5e7eb;border-left:3px solid var(--yellow,#ffc107);border-radius:8px;padding:10px 12px;margin:0 0 14px;background:#fff}
.gc-val-titulo{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:8px}
.gc-val-titulo > span:first-child{font-size:11px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;color:#111}
.gc-val-titulo > span:first-child i{color:#c9a227;margin-right:5px}
.gc-val-origen{font-size:11px;font-weight:800;border-radius:999px;padding:2px 10px}
.gc-val-origen.ok{background:#e7f6ec;color:#15803d}
.gc-val-origen.mano{background:#eef1f4;color:#475569}
.gc-val-origen.falta{background:#fff4d6;color:#8a6100}
.gc-val-origen button{border:0;background:none;color:#1d4ed8;font:inherit;text-decoration:underline;cursor:pointer;padding:0}
.gc-val-fila{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end}
.gc-val-fila label,.gc-val-fila > div{display:flex;flex-direction:column;gap:3px;min-width:120px;margin:0}
.gc-val-fila label.ancho{flex:1 1 220px}
.gc-val-fila small{font-size:9.5px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;color:#6b7280}
.gc-val-fila input{height:32px;border:1px solid #d1d5db;border-radius:6px;padding:0 9px;font:inherit;font-size:12.5px;font-weight:800;color:#111;background:#fff}
.gc-val-fila input:focus{border-color:var(--yellow,#ffc107);outline:none;box-shadow:0 0 0 3px rgba(255,193,7,.15)}
.gc-val-fila b{font-size:13px;color:#111;line-height:32px}
/* El botón y la ventana del informe del mes. */
.gc-informe{border:1px solid #bbe5c8;background:#e7f6ec;color:#15803d;height:31px;border-radius:6px;padding:0 13px;font-family:inherit;font-size:10px;font-weight:900;text-transform:uppercase;letter-spacing:.2px;cursor:pointer;display:inline-flex;align-items:center;gap:7px;white-space:nowrap}
.gc-informe:hover{background:#16a34a;color:#fff;border-color:#16a34a}
.gc-inf-fondo{position:fixed;inset:0;background:rgba(17,17,17,.55);z-index:1400;display:none;align-items:flex-start;justify-content:center;padding:60px 16px}
.gc-inf-fondo.abierto{display:flex}
.gc-inf-ventana{background:#fff;border-radius:12px;width:min(520px,100%);box-shadow:0 22px 60px rgba(0,0,0,.3);overflow:hidden}
.gc-inf-cab{display:flex;align-items:center;justify-content:space-between;background:#111;color:#fff;border-top:4px solid var(--yellow,#ffc107);padding:12px 16px}
.gc-inf-cab h3{margin:0;font-size:15px;font-weight:900;text-transform:uppercase;display:flex;gap:8px;align-items:center}
.gc-inf-cab h3 i{color:var(--yellow,#ffc107)}
.gc-inf-cerrar{border:0;background:none;color:#9ca3af;font-size:24px;cursor:pointer;line-height:1}
.gc-inf-cuerpo{padding:16px}
.gc-inf-cuerpo label{display:flex;flex-direction:column;gap:4px}
.gc-inf-cuerpo small{font-size:10px;font-weight:900;text-transform:uppercase;color:#555}
.gc-inf-cuerpo select{height:38px;border:1px solid #d1d5db;border-radius:8px;padding:0 10px;font:inherit;font-weight:800}
.gc-inf-cifras{display:flex;gap:10px;margin:14px 0 4px}
.gc-inf-cifras > div{flex:1 1 0;border:1px solid #e5e7eb;border-radius:8px;padding:8px 10px;display:flex;flex-direction:column;gap:2px}
.gc-inf-cifras b{font-size:15px}
.gc-inf-aviso{margin:10px 0 0;font-size:11.5px;font-weight:700;color:#7a5a00;background:#fffdf3;border:1px solid #f0d68a;border-radius:8px;padding:8px 10px}
.gc-inf-pie{display:flex;justify-content:flex-end;gap:8px;padding:12px 16px;border-top:1px solid #e5e7eb;background:#fafbfc}
.gc-exp-tile .calza{font-size:9.5px;color:#1d4ed8;font-weight:800}
.gc-exp-vacio{border:2px dashed #d7dee6;border-radius:12px;padding:44px 20px;text-align:center;color:#5b6675;font-weight:700;
    font-size:13px;line-height:2}
.gc-exp-vacio > i{font-size:50px;color:var(--yellow,#ffc107);display:block;margin-bottom:6px}
.gc-exp-nada{color:#5b6675;font-weight:700;font-size:12px;margin:18px 4px}
.gc-exp-progreso{display:flex;align-items:center;gap:12px;margin-bottom:12px;font-size:11.5px;font-weight:800;color:#5b6675}
.gc-exp-progreso .barra{flex:0 0 280px;height:8px;background:#eef1f4;border-radius:99px;overflow:hidden}
.gc-exp-progreso .barra span{display:block;height:100%;width:0;background:var(--yellow,#ffc107);transition:width .2s}
.gc-exp-aviso{position:relative;margin-bottom:12px;padding:9px 34px 9px 12px;border-radius:8px;font-size:12px;font-weight:700;line-height:1.6}
.gc-exp-aviso.bien{background:#e8f7ee;color:#147a35}
.gc-exp-aviso.mal{background:#fff4d6;color:#6b5200}
.gc-exp-cerrar-aviso{position:absolute;top:4px;right:8px;border:0;background:none;font-size:18px;cursor:pointer;color:inherit}
.gc-exp-link{border:0;background:none;padding:0;color:#1d4ed8;font-weight:900;text-decoration:underline;cursor:pointer;font-family:inherit;font-size:inherit}
/* La carpeta abierta */
/* La carpeta abierta: arriba el nombre en grande con sus botones. */
.gc-exp-cab{display:flex;align-items:center;gap:16px;flex-wrap:wrap;margin-bottom:14px}
.gc-exp-cab > i{font-size:52px;color:var(--yellow,#ffc107);filter:drop-shadow(0 2px 0 #d9a406)}
.gc-exp-titulo{flex:1;min-width:240px;display:flex;flex-direction:column;gap:2px}
.gc-exp-nombre{margin:0;width:100%;max-width:640px;font-family:inherit;font-size:20px;font-weight:900;color:#111;
    border:1px solid transparent;border-radius:6px;background:transparent;padding:3px 8px;margin-left:-8px}
input.gc-exp-nombre:hover{border-color:#d7dee6}
input.gc-exp-nombre:focus{outline:none;border-color:var(--yellow,#ffc107);background:#fff}
.gc-exp-sub{font-size:11.5px;font-weight:700;color:#5b6675}
.gc-exp-guardado{font-size:11px;font-weight:900;color:#147a35;margin-left:6px}
/* ¿Para cuántas personas? y un puesto por persona. */
/* El recuadro de personas: rótulo, número y estado en una línea; debajo los puestos. */
.gc-exp-personas{margin:0 0 16px;padding:12px 14px 14px;border:1px solid #e5e7eb;border-radius:10px;background:#fafbfc}
.gc-exp-personas-rotulo{display:inline-flex;align-items:center;gap:7px;color:#111;font-size:11px;margin-right:6px}
.gc-exp-personas-rotulo i{color:#c9a227}
.gc-exp-stepper{display:inline-flex;align-items:center;border:1px solid #d7dee6;border-radius:6px;background:#fff;overflow:hidden;height:28px}
.gc-exp-stepper button{width:28px;height:100%;border:0;background:#fff;font-size:15px;font-weight:900;color:#111;cursor:pointer;font-family:inherit}
.gc-exp-stepper button:hover{background:#fff4d6}
.gc-exp-stepper input{width:42px;height:100%;border:0;border-left:1px solid #eef0f3;border-right:1px solid #eef0f3;text-align:center;
    font-size:13px;font-weight:900;color:#111;-moz-appearance:textfield}
.gc-exp-stepper input::-webkit-outer-spin-button,.gc-exp-stepper input::-webkit-inner-spin-button{-webkit-appearance:none;margin:0}
.gc-exp-pregunta{font-size:11px;font-weight:800;color:#5b6675;text-transform:none;letter-spacing:0}
.gc-exp-personas-titulo{display:flex;align-items:center;gap:8px;margin-bottom:10px;font-size:10px;font-weight:900;
    text-transform:uppercase;letter-spacing:.3px;color:#5b6675}
.gc-exp-faltan{background:#fff4d6;color:#8a6100;border-radius:999px;padding:1px 9px;font-size:9.5px}
.gc-exp-completa{background:#e8f7ee;color:#147a35;border-radius:999px;padding:1px 9px;font-size:9.5px}
.gc-exp-personas-grilla{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:8px 14px}
.gc-exp-puesto{display:flex;align-items:center;gap:8px;min-width:0}
.gc-exp-puesto-n{flex:0 0 24px;height:24px;border-radius:50%;background:#111;color:var(--yellow,#ffc107);
    font-size:11px;font-weight:900;display:flex;align-items:center;justify-content:center}
.gc-exp-puesto .gc-exp-persona{flex:1;min-width:0;max-width:none}
.gc-exp-persona-fija{display:flex;flex-direction:column;line-height:1.3;font-size:12.5px}
.gc-exp-persona-fija small{font-size:10.5px;font-weight:700;color:#5b6675}
.gc-exp-persona-fija em{color:#8a6100;font-weight:800}
.gc-exp-persona-opciones button.usada{opacity:.45;cursor:not-allowed}
.gc-exp-persona-grupo{display:flex;align-items:center;gap:6px;padding:8px 10px 4px;font-size:9.5px;font-weight:900;
    text-transform:uppercase;letter-spacing:.4px;color:#9aa3ad;position:sticky;top:0;background:#fff}
.gc-exp-persona-grupo i{color:#c9a227}
/* El selector de persona: un botón con la persona elegida y, al abrirlo, la
   lista de usuarios activos con un buscador arriba. */
.gc-exp-persona{position:relative;max-width:380px}
.gc-exp-persona-actual{
    width:100%;min-height:40px;display:flex;align-items:center;gap:10px;padding:5px 12px;text-align:left;
    border:1px solid #d7dee6;border-radius:6px;background:#fff;cursor:pointer;font-family:inherit;
}
.gc-exp-persona-actual:hover,.gc-exp-persona-actual:focus{border-color:var(--yellow,#ffc107);outline:none}
.gc-exp-persona-actual > i{color:#5b6675;font-size:12px}
.gc-exp-persona-texto{flex:1;min-width:0;display:flex;flex-direction:column;line-height:1.25}
.gc-exp-persona-texto small{font-size:10.5px;font-weight:700;color:#5b6675;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.gc-exp-persona-nombre{font-size:13px;font-weight:900;color:#111;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.gc-exp-persona-vacia{color:#8a6100}
.gc-exp-persona-suelta{color:#5b6675;font-style:italic}
.gc-exp-persona-lista{
    position:absolute;top:calc(100% + 4px);left:0;width:min(440px,90vw);z-index:30;background:#fff;
    border:1px solid #d7dee6;border-radius:8px;box-shadow:0 14px 34px rgba(0,0,0,.18);padding:8px;
}
.gc-exp-persona-lista input{height:34px;font-size:12.5px;font-weight:700;margin-bottom:6px}
.gc-exp-persona-opciones{max-height:300px;overflow-y:auto}
.gc-exp-persona-opciones button{
    display:flex;flex-direction:column;align-items:flex-start;width:100%;text-align:left;border:0;background:#fff;
    padding:6px 10px;border-radius:6px;cursor:pointer;font-family:inherit;line-height:1.3;
}
.gc-exp-persona-opciones button b{font-size:12.5px;color:#111}
.gc-exp-persona-opciones button small{font-size:10.5px;font-weight:700;color:#5b6675}
.gc-exp-persona-opciones button:hover,.gc-exp-persona-opciones button.marcado{background:#fffbea}
.gc-exp-persona-opciones button.actual{background:#fff4d6}
.gc-exp-persona-opciones .gc-exp-persona-quitar{flex-direction:row;align-items:center;gap:8px;color:#b42318;font-size:11.5px;font-weight:900;
    border-bottom:1px solid #eef0f3;border-radius:6px 6px 0 0;margin-bottom:4px}
.gc-exp-persona-nada{padding:8px 10px;font-size:11.5px;font-weight:700;color:#5b6675}
.gc-exp-acciones{display:flex;gap:8px;flex-wrap:wrap}
.gc-exp-archivos{width:100%;border-collapse:collapse;font-size:12px}
.gc-exp-archivos th{background:#111;color:#fff;height:30px;font-size:10px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;text-align:left;padding:0 10px}
.gc-exp-archivos td{height:32px;padding:3px 10px;border-bottom:1px solid #eef0f3;font-weight:700;color:#5b6675}
.gc-exp-archivos .der{text-align:right}
.gc-exp-archivos tr:hover td{background:#fffdf3}
.gc-exp-archivos a{color:#111;font-weight:800;text-decoration:none;display:inline-flex;gap:9px;align-items:center}
.gc-exp-archivos a:hover span{color:#1d4ed8;text-decoration:underline}
.gc-exp-archivos a i{font-size:16px;width:18px;text-align:center}
.gc-exp-archivos .ico-pdf{color:#b42318}
.gc-exp-archivos .ico-xls{color:#147a35}
.gc-exp-archivos .ico-doc{color:#1d4ed8}
.gc-exp-archivos .ico-otro{color:#5b6675}
.gc-exp-quitar{border:1px solid #f5c6c2;background:#fff;color:#b42318;border-radius:5px;height:24px;padding:0 9px;
    font-family:inherit;font-size:10px;font-weight:900;text-transform:uppercase;cursor:pointer}
.gc-exp-quitar:hover{background:#fdecea}
.gc-exp-pista{margin:12px 2px 0;font-size:11px;font-weight:700;color:#9aa3ad}
.gc-papel-abrir{color:#1d4ed8;font-weight:900;font-size:11px;white-space:nowrap}
.gc-papel-sin{color:#b6bec8;font-size:11px}
.gc-guiado-fondo{
    position:fixed;inset:0;background:rgba(17,17,17,.55);z-index:1200;
    display:none;align-items:flex-start;justify-content:center;padding:28px 16px;
    overflow-y:auto;
}
.gc-guiado-fondo.abierto{display:flex}
.gc-guiado{
    background:#fff;border-radius:14px;width:min(760px,100%);
    box-shadow:0 22px 60px rgba(0,0,0,.3);display:flex;flex-direction:column;
    max-height:calc(100vh - 56px);
}
.gc-guiado-head{
    display:flex;align-items:center;justify-content:space-between;gap:14px;
    padding:16px 20px;border-bottom:1px solid #e5e7eb;
}
.gc-guiado-head h2{
    margin:0;font-size:17px;font-weight:900;color:#111;
    display:inline-flex;align-items:center;gap:10px;
}
.gc-guiado-cerrar{
    border:0;background:transparent;font-size:26px;line-height:1;color:#8a949e;cursor:pointer;padding:0 4px;
}
.gc-guiado-cerrar:hover{color:#111}

.gc-guiado-cuerpo{padding:6px 20px 18px;overflow-y:auto;display:flex;flex-direction:column;gap:4px}

.gc-paso{padding:16px 0;border-bottom:1px dashed #e5e7eb}
.gc-paso:last-child{border-bottom:0}
.gc-paso h3{
    margin:0 0 4px;font-size:13.5px;font-weight:900;color:#111;
    display:flex;align-items:center;gap:9px;
}
.gc-paso-num{
    flex:0 0 auto;width:21px;height:21px;border-radius:50%;
    background:var(--yellow,#ffc107);color:#111;
    font-size:11px;font-weight:900;display:inline-flex;align-items:center;justify-content:center;
}
.gc-opcional{
    font-size:9.5px;font-weight:900;text-transform:uppercase;letter-spacing:.4px;
    color:#7c8a95;background:#f1f4f7;border-radius:999px;padding:2px 8px;
}
.gc-paso-ayuda{margin:0 0 10px 30px;font-size:11.5px;color:#5b6675;line-height:1.5}

.gc-guiado-grid{
    display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;margin-left:30px;
}
.gc-guiado-grid .gc-ancho{grid-column:1/-1}
.gc-guiado-grid label,.gc-producto label{
    display:block;font-size:10px;font-weight:900;text-transform:uppercase;
    letter-spacing:.4px;color:#5b6675;margin-bottom:4px;
}

/* El PDF de la cotizacion: grande, porque es lo que hace facil el resto. */
.gc-soltar-cot{
    margin-left:30px;display:flex;flex-direction:column;align-items:center;gap:5px;
    padding:18px;border:2px dashed #d9c26a;border-radius:12px;background:#fffdf3;
    cursor:pointer;text-align:center;
}
.gc-soltar-cot:hover{background:#fff6d6;border-color:var(--yellow,#ffc107)}
.gc-soltar-cot.listo{border-style:solid;border-color:#bbe5c8;background:#f2faf5}
.gc-soltar-cot.leyendo{opacity:.6}
.gc-soltar-cot input{display:none}
.gc-soltar-cot > i{font-size:24px;color:#c79a06}
.gc-soltar-cot.listo > i{color:#15803d}
.gc-soltar-cot b{font-size:13px;color:#111}
.gc-soltar-cot span{font-size:11px;color:#5b6675}

.gc-soltar-chico{
    display:inline-flex;align-items:center;gap:8px;height:38px;padding:0 13px;
    border:1px dashed #d5dae1;border-radius:8px;background:#fff;color:#5b6675;
    font-size:11.5px;font-weight:700;cursor:pointer;
}
.gc-soltar-chico:hover{background:#f4f6f8}
.gc-soltar-chico.listo{border-style:solid;border-color:#bbe5c8;background:#f2faf5;color:#15803d}
.gc-soltar-chico input{display:none}

.gc-aviso-cot{
    margin:8px 0 0 30px;font-size:11.5px;line-height:1.5;color:#15803d;
    background:#f2faf5;border:1px solid #bbe5c8;border-radius:8px;padding:8px 11px;
}
.gc-aviso-cot.malo{color:#8a6100;background:#fff4d6;border-color:#f0d68a}

/* Una tarjeta por producto. */
.gc-producto{
    margin:0 0 10px 30px;padding:12px;border:1px solid #e5e7eb;border-radius:10px;background:#fafbfc;
    display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;position:relative;
}
.gc-producto .gc-ancho{grid-column:1/-1}
.gc-producto-quitar{
    position:absolute;top:8px;right:8px;border:0;background:transparent;
    color:#b42318;font-size:14px;cursor:pointer;padding:2px 5px;line-height:1;
}
.gc-producto-quitar:hover{color:#8a1a12}
.gc-guiado-mas{
    margin-left:30px;border:1px dashed #d5dae1;border-radius:8px;background:#fff;
    color:#5b6675;font-family:inherit;font-size:11.5px;font-weight:900;
    padding:8px 14px;cursor:pointer;display:inline-flex;align-items:center;gap:8px;
}
.gc-guiado-mas:hover{background:#f4f6f8;color:#111}

.gc-casilla{
    margin-left:30px;display:inline-flex;align-items:center;gap:9px;
    font-size:12.5px;font-weight:700;color:#111;cursor:pointer;
}
.gc-casilla input{width:17px;height:17px;accent-color:var(--yellow,#ffc107);cursor:pointer}

.gc-guiado-pie{
    display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;
    padding:14px 20px;border-top:1px solid #e5e7eb;background:#fafbfc;border-radius:0 0 14px 14px;
}
.gc-guiado-resumen{font-size:12px;color:#5b6675;font-weight:700}
.gc-guiado-pie .btn,.gc-guiado-pie .gc-btn-guardar{margin-left:8px}
.gc-agregar { border:1px dashed var(--yellow); background:#fffdf3; color:#8b6510; height:31px; border-radius:6px; padding:0 13px; font-family:inherit; font-size:10px; font-weight:900; text-transform:uppercase; letter-spacing:.2px; cursor:pointer; display:inline-flex; align-items:center; gap:7px; white-space:nowrap; }
        .gc-agregar:hover { background:#fff8e1; }
        .gc-pie-grilla { display:flex; gap:10px; align-items:center; justify-content:space-between; padding:14px 18px; background:#f9fafb; border-top:1px solid var(--line); flex-wrap:wrap; }
        .gc-pie-izq { display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
        .gc-aviso-cambios { font-size:11px; font-weight:900; color:#8a6500; display:none; }
        .gc-aviso-cambios.visible { display:inline; }

        /* El modal del anexo */
        <?php /* El CSS del tablero de "Por comprar" sale de tablero_lib.php: es el
                 mismo del tablero de tareas de la portada. */ ?>
        <?php tableroEstilos(); ?>

        /* El botón que abre el tablero. Va al medio de la cabecera negra, entre el
           buscador y el nombre del módulo. Lleva un solo margen automático a la
           derecha porque el buscador ya trae el suyo: entre los dos se reparten el
           espacio libre en partes iguales y el botón queda al centro del hueco. */
        .gc-btn-tablero { margin-right:auto; border:1px solid var(--yellow); background:#1a1a1a; color:var(--yellow); height:31px; border-radius:6px; padding:0 13px; font-family:inherit; font-size:10px; font-weight:900; text-transform:uppercase; letter-spacing:.2px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; white-space:nowrap; }
        .gc-btn-tablero:hover { background:var(--yellow); color:#111; }
        /* Cuántas hay esperando. Si no hay ninguna el número no se muestra. */
        .gc-btn-tablero .cuenta { background:var(--yellow); color:#111; border-radius:999px; min-width:18px; height:16px; padding:0 5px; font-size:10px; font-weight:900; display:inline-flex; align-items:center; justify-content:center; }
        .gc-btn-tablero:hover .cuenta { background:#111; color:var(--yellow); }

        /* El tablero dentro del recuadro que se abre. */
        /* Lleva .modal adelante a propósito: la regla general de .modal viene
           más abajo y con el mismo peso le ganaría. */
        .modal.gc-modal-tablero { width:min(1180px,100%); }
        .gc-tablero-scroll { max-height:min(420px,52vh); }
        .gc-tablero-pie { font-size:11px; font-weight:800; color:#6b7280; }
        .gc-tablero-pie b { color:#111; }

        /* =========================================================
           UN COLOR POR ESTADO EN EL TABLERO DE COMPRAS

           Colores suaves para distinguir estados sin que el tablero se vea
           chillón. El menú abierto queda neutro; el color aparece en la fila.

           Va acá y no en tablero_lib.php a propósito: es del tablero de compras.
           En la portada el tablero de tareas se queda con sus colores de siempre,
           donde el amarillo es "en curso".
           ========================================================= */
        #gcTableroCompras .fila-tarea.estado-por_hacer .col-num { box-shadow: inset 4px 0 0 #94a3b8; }
        #gcTableroCompras .fila-tarea.estado-en_curso .col-num { box-shadow: inset 4px 0 0 #d8a48f; }
        #gcTableroCompras .fila-tarea.estado-orden_compra .col-num { box-shadow: inset 4px 0 0 #c7a252; }
        #gcTableroCompras .fila-tarea.estado-listo .col-num { box-shadow: inset 4px 0 0 #6aa889; }
        #gcTableroCompras .fila-tarea.estado-cancelado .col-num { box-shadow: inset 4px 0 0 #c97b7b; }
        #gcTableroCompras .fila-tarea.estado-cancelado .col-tarea b { color: #6b7280; text-decoration: line-through; }

        /* La lista que se abre al apretar: todas las opciones comparten el mismo tono. */

        /* =========================================================
           EL SELECTOR DE ESTADO, HECHO POR NOSOTROS

           El desplegable del navegador pinta la opción elegida con el azul de
           Windows y eso no se puede cambiar con CSS. Así que ese desplegable
           queda escondido —el motor del tablero sigue trabajando con él— y
           arriba se ve este botón, con el estado escrito.

           La lista que se abre es una sola para todo el tablero (#gcEstadoLista)
           y va pegada al body con position:fixed, igual que el globito de la
           descripción: si fuera hija de la celda, el scroll del listado la
           cortaría.
           ========================================================= */
        .gc-estado { position: relative; }
        /* Escondido pero presente: sigue siendo el que guarda el dato. */
        .gc-estado-real { position: absolute; width: 1px; height: 1px; opacity: 0; pointer-events: none; }

        .gc-estado-btn {
            width: 100%; height: 24px; border: 1px solid #cbd5e1; border-radius: 7px; background: #f8fafc;
            font-family: inherit; font-size: 10.5px; font-weight: 900; color: #1f2937; cursor: pointer;
            padding: 0 6px; display: flex; align-items: center; justify-content: space-between; gap: 5px;
        }
        .gc-estado-btn i { font-size: 8px; opacity: .55; }
        .gc-estado-texto { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

        /* El menú abierto queda neutro; los colores se aplican solo al botón ya elegido. */
        #gcTableroCompras .estado-por_hacer .gc-estado-btn,
        #gcEstadoLista .gc-estado-op.estado-por_hacer,
        #gcTableroCompras .estado-en_curso .gc-estado-btn,
        #gcEstadoLista .gc-estado-op.estado-en_curso,
        #gcTableroCompras .estado-orden_compra .gc-estado-btn,
        #gcEstadoLista .gc-estado-op.estado-orden_compra,
        #gcTableroCompras .estado-listo .gc-estado-btn,
        #gcEstadoLista .gc-estado-op.estado-listo,
        #gcTableroCompras .estado-cancelado .gc-estado-btn,
        #gcEstadoLista .gc-estado-op.estado-cancelado { background: #f8fafc; border-color: #cbd5e1; color: #1f2937; }
        #gcTableroCompras .estado-en_curso .gc-estado-btn { background: #fff1ed; border-color: #e8b8a7; color: #8a4b3a; }
        #gcTableroCompras .estado-orden_compra .gc-estado-btn { background: #fff8e6; border-color: #dec27a; color: #735b12; }
        #gcTableroCompras .estado-listo .gc-estado-btn { background: #edf8f2; border-color: #9bcfb3; color: #1f6b45; }
        #gcTableroCompras .estado-cancelado .gc-estado-btn { background: #fff0f0; border-color: #e1a5a5; color: #9b2f2f; }

        /* La lista que se abre. */
        #gcEstadoLista {
            position: fixed; z-index: 4000; min-width: 150px; display: none;
            background: #fff; border: 1px solid #d8dde3; border-radius: 9px; padding: 4px;
            box-shadow: 0 12px 28px rgba(0, 0, 0, .18);
        }
        #gcEstadoLista.abierta { display: block; }
        #gcEstadoLista .gc-estado-op {
            width: 100%; border: 1px solid transparent; border-radius: 6px; margin: 2px 0; padding: 0 8px; height: 26px;
            font-family: inherit; font-size: 11px; font-weight: 900; text-align: left; cursor: pointer;
            display: flex; align-items: center; gap: 7px; white-space: nowrap;
        }
        /* Al pasar el mouse se oscurece su propio color, sin azul de por medio. */
        #gcEstadoLista .gc-estado-op:hover { filter: brightness(.94); }
        /* El que está puesto ahora lleva su tilde, en vez del azul del navegador. */
        #gcEstadoLista .gc-estado-op.es-actual::before { content: "\f00c"; font-family: "Font Awesome 6 Free"; font-weight: 900; font-size: 9px; }
        #gcEstadoLista .gc-estado-op:not(.es-actual)::before { content: ""; width: 9px; }

        /* Cuando una compra llega del tablero, el botón de subir la cotización
           parpadea un rato: es el camino corto para llenar la fila. */
        .gc-leer-cot.gc-cot-llamando { animation:gcLlamandoCot 1.1s ease-in-out infinite; }
        @keyframes gcLlamandoCot { 0%,100% { box-shadow:0 0 0 0 rgba(255,193,7,.9); } 50% { box-shadow:0 0 0 5px rgba(255,193,7,0); } }

        .modal-backdrop { position:fixed; inset:0; background:rgba(0,0,0,.58); z-index:3000; display:none; align-items:center; justify-content:center; padding:22px; }
        .modal-backdrop.open { display:flex; }
        .modal { width:min(1120px,100%); max-height:92vh; display:flex; flex-direction:column; background:#fff; border-radius:12px; overflow:hidden; }
        .modal-head { min-height:58px; background:#111; color:#fff; border-top:5px solid var(--yellow); display:flex; align-items:center; justify-content:space-between; gap:12px; padding:10px 18px; }
        .modal-head h2 { margin:0; font-size:14px; font-weight:900; text-transform:uppercase; letter-spacing:.4px; }
        .modal-head .sub { display:block; margin-top:3px; font-size:11px; font-weight:700; color:#cbd5e1; text-transform:none; letter-spacing:0; }
        .modal-cerrar { background:none; border:0; color:#fff; font-size:26px; line-height:1; cursor:pointer; padding:0 4px; }
        .modal-cerrar:hover { color:var(--yellow); }
        .modal-body { padding:16px 18px; overflow-y:auto; }
        .modal-pie { padding:13px 18px; background:#f9fafb; border-top:1px solid var(--line); display:flex; gap:10px; justify-content:space-between; align-items:center; flex-wrap:wrap; }

        /* El anexo con las mismas medidas de la grilla: una línea por proveedor. */
        table.gc-anexo-tabla { width:100%; border-collapse:collapse; font-size:12px; }
        .gc-anexo-tabla th {
            height:26px; padding:3px 7px; background:#111; color:#fff; font-size:9.5px; font-weight:900;
            text-transform:uppercase; letter-spacing:.3px; text-align:left; border:1px solid #2b2b2b; white-space:nowrap;
        }
        .gc-anexo-tabla td {
            height:26px; padding:2px 7px; border:1px solid #e3e6ea; vertical-align:middle;
            font-size:12px; font-weight:700; color:#1f2937; white-space:nowrap;
        }
        .gc-anexo-tabla tr.es-elegida td { background:#fffdf3; }
        .gc-anexo-tabla .form-control { height:22px; font-size:11.5px; padding:0 5px; border-radius:4px; }
        .gc-anexo-tabla input[type=file].form-control { height:22px; padding:1px 4px; font-size:10.5px; }
        .gc-anexo-tabla input.gc-precio { width:92px; text-align:right; }
        .gc-anexo-tabla input.gc-numero { width:104px; }
        .gc-anexo-tabla .cen { text-align:center; }
        .gc-quitar { width:22px; height:22px; border:0; border-radius:5px; background:#fee2e2; color:#dc2626; cursor:pointer; display:inline-flex; align-items:center; justify-content:center; font-size:10px; }
        .gc-quitar:hover { background:#dc2626; color:#fff; }
        .gc-pdf-actual { display:inline-flex; align-items:center; gap:6px; font-size:11px; font-weight:900; color:var(--blue); text-decoration:none; }
        .gc-pdf-actual:hover { text-decoration:underline; }
        .gc-nota { margin:12px 0 0; font-size:11.5px; color:#6b7280; font-weight:700; line-height:1.5; }
        .gc-nota-alerta { color:#8a6500; }

        /* El cierre de la compra: OC, factura y motivo, una línea cada uno. */
        .gc-cierre { margin-top:10px; padding-top:9px; border-top:1px solid #111; }
        .gc-cierre-linea {
            display:grid; grid-template-columns:62px auto auto minmax(0,1fr); gap:9px;
            align-items:center; margin-bottom:4px;
        }
        /* Botón chico para adjuntar, en vez del campo de archivo del navegador. */
        .gc-subir {
            display:inline-flex; align-items:center; gap:5px; height:22px; padding:0 9px;
            border:1px dashed #b9c2cd; border-radius:5px; background:#fff; color:#37414d;
            font-family:inherit; font-size:9.5px; font-weight:900; text-transform:uppercase;
            letter-spacing:.2px; cursor:pointer; white-space:nowrap;
        }
        .gc-subir:hover { border-color:var(--yellow); background:#fffdf3; color:#111; }
        .gc-subir i { font-size:9px; }
        /* Al elegir un archivo se ve su nombre en verde: es la señal de que quedó
           tomado, aunque todavía no se haya guardado. */
        .gc-elegido { font-size:10.5px; font-weight:900; color:#147a35; white-space:nowrap; overflow:hidden;
                      text-overflow:ellipsis; max-width:190px; }
        .gc-elegido:not(:empty)::before { content:'\f00c'; font-family:'Font Awesome 6 Free'; font-weight:900; margin-right:4px; }
        /* La celda del PDF en el anexo: el que está, el botón y lo recién elegido. */
        .gc-pdf-celda { display:inline-flex; align-items:center; gap:7px; max-width:100%; }
        .gc-sin-pdf { font-size:10.5px; font-weight:700; color:#9aa3ad; }
        .gc-cierre-rotulo { font-size:9.5px; font-weight:900; text-transform:uppercase; color:#111; letter-spacing:.3px; }
        .gc-cierre-linea .form-control { height:22px; font-size:11.5px; padding:0 5px; border-radius:4px; }
        .gc-cierre-linea input[type=file].form-control { height:22px; padding:1px 4px; font-size:10.5px; }
        .gc-cierre-archivo { font-size:10.5px; font-weight:900; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .gc-cierre-linea textarea {
            grid-column:2 / -1; width:100%; padding:4px 6px; font-family:inherit; font-size:11.5px; font-weight:700;
            color:#1f2937; border:1px solid #d1d5db; border-radius:4px; outline:none; resize:vertical; line-height:1.35;
        }
        .gc-cierre-linea textarea:focus { border-color:var(--yellow); box-shadow:0 0 0 2px rgba(255,193,7,.18); }
        .gc-cierre-linea textarea[readonly] { background:#f9fafb; }
        @media (max-width:760px) { .gc-cierre-linea { grid-template-columns:62px minmax(0,1fr); }
                                   .gc-cierre-linea textarea { grid-column:1 / -1; } }

        /* Guardar: el botón y, pegado a él, el menú chico para elegir si además
           va al inventario. Sin modal: es una decisión de dos opciones. */
        .gc-guardar-zona { display:flex; align-items:center; gap:8px; }
        .gc-guardar-ancla { position:relative; }
        .gc-btn-guardar {
            height:31px; padding:0 16px; border:0; border-radius:6px; background:#111; color:var(--yellow);
            font-family:inherit; font-size:10px; font-weight:900; text-transform:uppercase; letter-spacing:.2px;
            cursor:pointer; display:inline-flex; align-items:center; justify-content:center;
        }
        .gc-btn-guardar:hover:not(:disabled) { background:#000; }
        .gc-btn-guardar:disabled { opacity:.45; cursor:not-allowed; }
        .gc-btn-cancelar {
            height:31px; padding:0 16px; border:1px solid var(--line); border-radius:6px; background:#fff; color:#6b7280;
            font-family:inherit; font-size:10px; font-weight:900; text-transform:uppercase; letter-spacing:.2px; cursor:pointer;
        }
        .gc-btn-cancelar:hover:not(:disabled) { background:#f3f4f6; color:#111; }
        .gc-btn-cancelar:disabled { opacity:.45; cursor:not-allowed; }
        /* El comprobante: vive en el pie del anexo, a la izquierda. */
        .gc-btn-pdf {
            height:31px; padding:0 14px; border:1px solid #f1c7cd; border-radius:6px; background:#fdf2f4; color:#b82130;
            font-family:inherit; font-size:10px; font-weight:900; text-transform:uppercase; letter-spacing:.2px;
            cursor:pointer; display:inline-flex; align-items:center; gap:7px; text-decoration:none; white-space:nowrap;
        }
        .gc-btn-pdf:hover { background:#fbe4e8; color:#8f1a26; }

        .gc-menu-guardar {
            display:none; position:absolute; bottom:calc(100% + 6px); right:0; z-index:2500; min-width:232px;
            background:#fff; border:1px solid var(--line); border-radius:9px; padding:5px;
            box-shadow:0 10px 26px rgba(15,23,42,.16);
        }
        .gc-menu-guardar.abierto { display:block; }
        .gc-menu-guardar button {
            display:flex; align-items:center; gap:9px; width:100%; text-align:left;
            padding:8px 10px; border:0; border-radius:6px; background:transparent;
            font-family:inherit; font-size:12px; font-weight:900; color:#111; cursor:pointer; white-space:nowrap;
        }
        .gc-menu-guardar button:hover { background:#fffdf3; }
        .gc-menu-guardar button i { width:14px; color:#8b6510; font-size:12px; }
        .gc-menu-aviso { display:none; padding:5px 10px 3px; font-size:10.5px; font-weight:700; color:#8a6500; line-height:1.4; }
        .gc-menu-aviso.visible { display:block; }

        body.solo-lectura .admin-only { display:none !important; }

        @media (max-width:900px) {
            .content { padding:14px; }
            .gc-filtros .gc-buscar { min-width:100%; }
        }
    </style>
</head>
<body class="<?= $puedeEditar ? 'modo-admin' : 'solo-lectura' ?>">
<?php include 'sidebar.php'; ?>

<main class="main-content">
    <section class="content">

        <?php if ($mensaje !== ''): ?>
            <div class="alerta <?= h($tipoMensaje) ?>"><?= h($mensaje) ?></div>
        <?php endif; ?>

        <?php /* ------------------------------------------------ la grilla

                 Ojo con el orden: la cabecera queda FUERA del formulario de la
                 grilla, porque el buscador es un formulario propio (GET) y HTML
                 no permite anidar formularios: el navegador descarta el interno
                 y el buscador dejaría de funcionar. */ ?>
        <?php /* Dos vistas: las carpetas (el respaldo, como en el computador) y la
                 tabla de compras de siempre. Se abre en la que se usó la última vez;
                 la primera vez, en carpetas. El script va pegado para que no se vea
                 un parpadeo de la otra vista mientras carga. */ ?>
        <section class="maestro gc-principal" id="gcPrincipal" data-vista="carpetas">
            <script>try { var v = localStorage.getItem('gcVista'); if (v === 'tabla') document.getElementById('gcPrincipal').dataset.vista = 'tabla'; } catch (e) {}</script>
                <div class="maestro-head">
                    <?php /* El buscador va a la izquierda; el nombre del módulo y el
                             botón de agregar, a la derecha. Busca por producto,
                             proveedor, usuario final o N° de cotización. */ ?>
                    <?php /* autocomplete apagado: si no, el navegador ofrece todo lo que
                             se escribió antes en cualquier campo llamado "q" del sistema. */ ?>
                    <?php /* Filtra mientras se escribe, sobre las filas que ya están en
                             la página: no recarga ni hay que apretar Enter. El submit se
                             anula por lo mismo. */ ?>
                    <form method="GET" class="gc-buscador" autocomplete="off"
                          onsubmit="return false">
                        <span class="gc-buscador-caja">
                            <i class="fas fa-search"></i>
                            <input type="search" id="gcBuscar" name="q" value="<?= h($q) ?>"
                                   autocomplete="off" spellcheck="false"
                                   oninput="gcBuscarAhora(this.value)"
                                   placeholder="Buscar compra..."
                                   title="Busca por producto, proveedor, usuario final o N° de cotización">
                            <a href="#" class="gc-buscador-limpiar" id="gcLimpiarBusqueda"
                               onclick="gcLimpiarBusqueda(); return false;" title="Ver todas"
                               style="display:none">&times;</a>
                        </span>
                    </form>

                    <?php /* El botón que abre la lista de lo que falta comprar. Lleva su
                             nombre escrito y, al lado, cuántas hay esperando. */ ?>
                    <button type="button" class="gc-btn-tablero" onclick="gcAbrirTablero()"
                            title="Lo que falta comprar: se anota acá y después se registra en la grilla">
                        <i class="fas fa-cart-shopping"></i> Por comprar
                        <?php if ($compras_pendientes > 0): ?><span class="cuenta"><?= (int)$compras_pendientes ?></span><?php endif; ?>
                    </button>

                    <div class="gc-head-derecha">
                        <h2 class="maestro-title">
                            <i class="fas fa-clipboard-list"></i> Gestión de compras
                        </h2>

                        <div class="gc-vistas" role="tablist">
                            <button type="button" data-vista="carpetas" onclick="gcVista('carpetas')"><i class="fas fa-folder"></i> Carpetas</button>
                            <button type="button" data-vista="tabla" onclick="gcVista('tabla')"><i class="fas fa-table-list"></i> Tabla de compras</button>
                        </div>

                        <?php if ($puedeEditar): ?>
                            <?php /* Las compras de un mes con sus valores, en Excel. */ ?>
                            <button type="button" class="gc-informe admin-only solo-carpetas" onclick="gcInformeAbrir()"
                                    title="Bajar a Excel las compras de un mes, con sus valores">
                                <i class="fas fa-file-excel"></i> Informe del mes
                            </button>
                        <?php endif; ?>
                        <?php if ($puedeEditar): ?>
                            <button type="button" class="gc-agregar admin-only solo-carpetas" onclick="gcExpElegirCarpetas()"
                                    title="Elegir la carpeta COMPRAS FINALIZADAS entera, o una carpeta suelta">
                                <i class="fas fa-folder-plus"></i> Subir carpetas
                            </button>
                        <?php endif; ?>

                        <?php if ($puedeEditar): ?>
                            <?php /* En la tabla, un solo botón: agregar una compra paso a paso.
                                     "En la grilla" y "Buscar papeles" se sacaron a pedido: sobraban
                                     (los papeles se buscan en Carpetas). gcAgregarFila() sigue,
                                     porque la usa "Por comprar" al registrar. */ ?>
                            <button type="button" class="gc-agregar admin-only solo-tabla" onclick="gcAbrirGuiado()">
                                <i class="fas fa-plus"></i> Agregar compra
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

            <?php /* =========================================================
                     LAS CARPETAS: una por compra, como en COMPRAS FINALIZADAS.
                     Se abre y adentro están los documentos. El javascript la
                     pinta con GC_CARPETAS.
                     ========================================================= */ ?>
            <div class="gc-exp solo-carpetas" id="gcExp">
                <div class="gc-exp-barra">
                    <div class="gc-exp-ruta" id="gcExpRuta"></div>
                    <span class="gc-exp-cuenta" id="gcExpCuenta"></span>
                </div>
                <div class="gc-exp-progreso" id="gcExpProgreso" hidden>
                    <div class="barra"><span id="gcExpBarra"></span></div>
                    <span id="gcExpProgresoTxt"></span>
                </div>
                <div class="gc-exp-aviso" id="gcExpAviso" hidden></div>
                <div class="gc-exp-zona" id="gcExpZona"></div>
                <?php if ($puedeEditar): ?>
                    <input type="file" id="gcExpInputCarpetas" webkitdirectory directory multiple hidden
                           onchange="gcExpDesdeInput(this, false)">
                    <input type="file" id="gcExpInputArchivos" multiple hidden
                           onchange="gcExpDesdeInput(this, true)">
                <?php endif; ?>
            </div>

            <?php /* Recién acá empieza el formulario que guarda la grilla. Va como
                     multipart porque la cotización en PDF viaja con su fila. */ ?>
            <form method="POST" id="formGrilla" class="solo-tabla" autocomplete="off" enctype="multipart/form-data">
                <input type="hidden" name="accion" value="guardar_grilla">
                <?php /* Lo llena el diálogo de "dónde guardar": ambos | solo_compras */ ?>
                <input type="hidden" name="destino" id="gcDestino" value="ambos">
                <?php /* Cuando se aprieta el anexo de una fila sin guardar, viaja acá
                         la clave de esa fila: el servidor guarda y vuelve con su anexo
                         abierto. */ ?>
                <input type="hidden" name="abrir_anexo" id="gcAbrirAnexoClave" value="">
                <input type="hidden" name="volver_q" value="<?= h($q) ?>">
                <input type="hidden" name="volver_desde" value="<?= h($desde) ?>">
                <input type="hidden" name="volver_hasta" value="<?= h($hasta) ?>">

                <div class="table-wrap">
                    <table class="gc-tabla">
                        <thead>
                            <?php /* Los anchos van repartidos a propósito: si el detalle se
                                     queda con todo el espacio sobrante, la fila muestra un
                                     hueco enorme al medio. */ ?>
                            <tr>
                                <th class="col-num">#</th>
                                <?php /* Columna propia para subir el PDF: al lado de la fecha
                                         no se entendía qué era ese botón. Aparece solo
                                         mientras hay una fila abierta (ver .gc-col-cot). */ ?>
                                <?php if ($puedeEditar): ?>
                                    <th style="width:96px" class="cen gc-col-cot">Cotización</th>
                                <?php endif; ?>
                                <th style="width:110px">Fecha</th>
                                <th style="width:92px">Nº Cotización</th>
                                <th style="width:16%">Proveedor</th>
                                <th style="width:96px">Categoría</th>
                                <th style="width:36%">Detalle producto</th>
                                <th style="width:70px" class="der">Cantidad</th>
                                <th style="width:96px" class="der">Precio neto</th>
                                <th style="width:16%">Usuario final</th>
                                <th style="width:68px" class="cen">Anexo</th>
                                <th style="width:<?= $puedeEditar ? 52 : 24 ?>px"></th>
                            </tr>
                        </thead>
                        <tbody id="gcCuerpo">
                        <?php
                        /* Todos los papeles en una sola lista, para el buscador de abajo.
                           Se arma acá porque los datos ya están cargados: no hay consulta
                           nueva ni tabla nueva. */
                        $papelesTodos = [];
                        foreach ($compras as $cp) {
                            $idP = (int)$cp['id'];
                            $comun = [
                                'compra_id' => $idP,
                                'fecha' => (string)$cp['fecha'],
                                'producto' => (string)($cp['producto'] ?? ''),
                                'cot_numero' => (string)($cp['numero_cotizacion'] ?? ''),
                                'usuario' => (string)($cp['usuario'] ?? ''),
                            ];
                            foreach (($anexos[$idP] ?? []) as $cot) {
                                $papelesTodos[] = $comun + [
                                    'tipo' => (int)($cot['elegida'] ?? 0) === 1 ? 'Cotización elegida' : 'Cotización',
                                    'clase' => (int)($cot['elegida'] ?? 0) === 1 ? 'elegida' : 'cot',
                                    'proveedor' => (string)($cot['proveedor'] ?? ''),
                                    'nombre' => (string)($cot['nombre'] ?? ''),
                                    'monto' => (string)($cot['precio'] ?? ''),
                                    'link' => trim((string)($cot['archivo'] ?? '')) !== ''
                                        ? 'descargar_gestion_compra.php?cot=' . (int)$cot['id'] : '',
                                ];
                            }
                            if (trim((string)($cp['archivo_oc'] ?? '')) !== '') {
                                $papelesTodos[] = $comun + [
                                    'tipo' => 'Orden de compra', 'clase' => 'oc',
                                    'proveedor' => (string)($cp['proveedor'] ?? ''),
                                    'nombre' => basename((string)$cp['archivo_oc']),
                                    'monto' => (string)($cp['precio_neto'] ?? ''),
                                    'link' => 'descargar_gestion_compra.php?compra=' . $idP . '&tipo=oc',
                                ];
                            }
                            if (trim((string)($cp['archivo_factura'] ?? '')) !== '') {
                                $papelesTodos[] = $comun + [
                                    'tipo' => 'Factura', 'clase' => 'fac',
                                    'proveedor' => (string)($cp['proveedor'] ?? ''),
                                    'nombre' => basename((string)$cp['archivo_factura']),
                                    'monto' => (string)($cp['precio_neto'] ?? ''),
                                    'link' => 'descargar_gestion_compra.php?compra=' . $idP . '&tipo=factura',
                                ];
                            }
                        }
                        ?>
                        <?php $nFila = 0; foreach ($compras as $c):
                            $nFila++;
                            $idC = (int)$c['id'];
                            $cantidad = (int)$c['cantidad'];
                            $cargado = (int)$c['cantidad_cargada_bodega'];
                            $aviso = trim((string)($c['bodega_aviso'] ?? ''));
                            $anexoFilas = $anexos[$idC] ?? [];
                            $tieneElegida = false;
                            foreach ($anexoFilas as $af) { if ((int)$af['elegida'] === 1) { $tieneElegida = true; break; } }
                            /* Los datos de la fila viajan en el propio <tr>: así el lápiz
                               puede reconstruir los campos sin preguntarle al servidor. */
                            $jsonFila = [
                                'id' => $idC,
                                'fecha' => (string)$c['fecha'],
                                'numero' => (string)($c['numero_cotizacion'] ?? ''),
                                'proveedor' => (string)($c['proveedor'] ?? ''),
                                'categoria' => (string)($c['categoria'] ?? ''),
                                'producto' => (string)$c['producto'],
                                'cantidad' => $cantidad,
                                'precio' => $c['precio_neto'] === null ? '' : (string)(int)round((float)$c['precio_neto']),
                                'usuario' => (string)($c['usuario'] ?? ''),
                                'a_bodega' => (int)$c['a_bodega'],
                            ];
                        ?>
                            <tr data-id="<?= $idC ?>"
                                data-fila='<?= h(json_encode($jsonFila, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_APOS)) ?>'>
                                <?php
                                    /* El estado del inventario va como un ícono en la misma
                                       línea: en la planilla de usuarios ninguna celda gasta
                                       una segunda línea. */
                                    if ((int)$c['a_bodega'] !== 1) {
                                        $bodClase = 'no'; $bodIcono = 'fa-box'; $bodTitulo = 'Solo en gestión de compras, no suma al inventario';
                                    } elseif ($aviso !== '') {
                                        $bodClase = 'mal'; $bodIcono = 'fa-triangle-exclamation'; $bodTitulo = $aviso;
                                    } elseif ($cargado === $cantidad && $cantidad > 0) {
                                        $bodClase = 'si'; $bodIcono = 'fa-box'; $bodTitulo = 'Sumado al inventario de bodega';
                                    } else {
                                        $bodClase = 'no'; $bodIcono = 'fa-box-open'; $bodTitulo = 'Pendiente de cargar al inventario';
                                    }
                                    /* El precio neto es el total de la compra; cuando son
                                       varias unidades se dice cuánto sale cada una. */
                                    $tituloPrecio = ($c['precio_neto'] !== null && $cantidad > 1)
                                        ? 'Son ' . $cantidad . ' unidades: ' . moneyGc((float)$c['precio_neto'] / $cantidad) . ' cada una'
                                        : '';
                                ?>
                                <td class="col-num"><?= $nFila ?></td>
                                <?php /* Vacía: el PDF se sube cuando la fila está abierta. */ ?>
                                <?php if ($puedeEditar): ?><td class="gc-col-cot"></td><?php endif; ?>
                                <td class="gc-num"><?= h(fechaGc((string)$c['fecha'])) ?></td>
                                <td class="gc-num"><?= trim((string)($c['numero_cotizacion'] ?? '')) !== '' ? h($c['numero_cotizacion']) : '<span class="vacio">—</span>' ?></td>
                                <td><?= trim((string)$c['proveedor']) !== '' ? h($c['proveedor']) : '<span class="vacio">—</span>' ?></td>
                                <td><?= trim((string)($c['categoria'] ?? '')) !== '' ? h($c['categoria']) : '<span class="vacio">—</span>' ?></td>
                                <td class="gc-prod" title="<?= h($c['producto']) ?>"><b class="gc-prod-txt"><?= h($c['producto']) ?></b></td>
                                <td class="der gc-num">
                                    <?= number_format($cantidad, 0, ',', '.') ?>
                                    <i class="fas <?= $bodIcono ?> gc-bod <?= $bodClase ?>" title="<?= h($bodTitulo) ?>"></i>
                                </td>
                                <td class="der gc-num" title="<?= h($tituloPrecio) ?>">
                                    <?= $c['precio_neto'] === null ? '<span class="vacio">—</span>' : h(moneyGc($c['precio_neto'])) ?>
                                </td>
                                <?php
                                    /* En el listado cada persona sale como su propia etiqueta, así
                                       se ve de una que la compra fue para varios. Se separan por
                                       coma, por " y " o por " / ", como estén escritos. */
                                    $quienesFila = preg_split('/\s*(?:,|\/|\s+y\s+|\s+e\s+)\s*/iu', trim((string)$c['usuario']));
                                    $quienesFila = array_values(array_filter(array_map('trim', $quienesFila), fn($n) => $n !== ''));
                                ?>
                                <td>
                                    <?php if (!$quienesFila): ?>
                                        <span class="vacio">—</span>
                                    <?php else: ?>
                                        <span class="gc-quienes">
                                            <?php foreach ($quienesFila as $quien): ?>
                                                <span class="gc-quien"><?= h($quien) ?></span>
                                            <?php endforeach; ?>
                                            <?php if (count($quienesFila) > 1): ?>
                                                <span class="gc-quienes-n" title="Esta compra fue para <?= count($quienesFila) ?> personas"><?= count($quienesFila) ?></span>
                                            <?php endif; ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="cen">
                                    <?php /* Los papeles de esta compra, como en la carpeta del disco:
                                             las cotizaciones que se pidieron, la orden de compra y la
                                             factura. Lo que está va en color y lo que falta apagado,
                                             para verlo sin tener que abrir la compra. */ ?>
                                    <?php
                                        $nCot = count($anexoFilas);
                                        $tieneOc = trim((string)($c['archivo_oc'] ?? '')) !== '';
                                        $tieneFac = trim((string)($c['archivo_factura'] ?? '')) !== '';

                                        /* El título dice en palabras lo mismo que las marcas. */
                                        $dice = [];
                                        $dice[] = $nCot === 0 ? 'sin cotizaciones'
                                                : ($nCot === 1 ? '1 cotización' : $nCot . ' cotizaciones');
                                        $dice[] = $tieneOc  ? 'con orden de compra' : 'sin orden de compra';
                                        $dice[] = $tieneFac ? 'con factura' : 'sin factura';
                                        if ($nCot > 0 && !$tieneElegida) $dice[] = 'falta marcar a quién se le compró';
                                    ?>
                                    <button type="button"
                                            class="gc-papeles <?= ($nCot || $tieneOc || $tieneFac) ? 'tiene' : '' ?>"
                                            onclick="gcAbrirAnexo(<?= $idC ?>)"
                                            title="<?= h(ucfirst(implode(' · ', $dice))) ?>">
                                        <span class="gc-papel <?= $nCot ? 'si' : 'no' ?>">
                                            <i class="fas fa-file-lines"></i><?= $nCot ?: '' ?>
                                        </span>
                                        <span class="gc-papel <?= $tieneOc ? 'si' : 'no' ?>">OC</span>
                                        <span class="gc-papel <?= $tieneFac ? 'si' : 'no' ?>">FC</span>
                                    </button>
                                </td>
                                <td>
                                    <div class="gc-acciones">
                                        <?php /* El comprobante en PDF vive dentro del anexo: acá afuera,
                                                 como ícono suelto, no se entendía qué era.

                                                 El lápiz para corregir la fila está sacado a pedido
                                                 hasta arreglar lo que hacía mal (gcEditarFila sigue
                                                 en el archivo, sin nada que la llame). */ ?>
                                        <?php if ($puedeEditar): ?>
                                            <button type="button" class="btn red sm admin-only" onclick="gcPedirEliminar(<?= $idC ?>, this)" title="Eliminar">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if (!$compras): ?>
                    <div class="gc-vacio">
                        <i class="fas fa-circle-info"></i>
                        <?= ($q !== '' || $desde !== '' || $hasta !== '')
                            ? 'No hay compras que calcen con la búsqueda.'
                            : 'Todavía no hay compras cargadas. Aprieta “Agregar compra” para empezar.' ?>
                    </div>
                <?php endif; ?>

                <?php if ($puedeEditar): ?>
                <?php /* "Agregar compra" está solo arriba, en la barra: acá abajo
                         va únicamente el guardado. */ ?>
                <div class="gc-pie-grilla admin-only">
                    <div class="gc-pie-izq">
                        <span class="gc-aviso-cambios" id="gcAvisoCambios">
                            <i class="fas fa-triangle-exclamation"></i> Tienes cambios sin guardar.
                        </span>
                    </div>
                    <?php /* El botón no envía directo: abre un menú chico, pegado a él,
                             para elegir si además va al inventario. */ ?>
                    <div class="gc-guardar-zona">
                        <div class="gc-guardar-ancla">
                            <div class="gc-menu-guardar" id="gcMenuGuardar" aria-hidden="true">
                                <button type="button" onclick="gcGuardarCon('ambos')">
                                    <i class="fas fa-boxes-stacked"></i> Guardar en inventario
                                </button>
                                <button type="button" onclick="gcGuardarCon('solo_compras')">
                                    <i class="fas fa-clipboard-list"></i> Solo en compras
                                </button>
                                <span class="gc-menu-aviso" id="gcMenuAviso"></span>
                            </div>
                            <button type="button" class="gc-btn-guardar" id="gcBtnGuardar"
                                    onclick="gcPedirDestino()" disabled>
                                Guardar
                            </button>
                        </div>
                        <button type="button" class="gc-btn-cancelar" id="gcBtnCancelar"
                                onclick="gcCancelarCambios()" disabled>
                            Cancelar
                        </button>
                    </div>
                </div>
                <?php endif; ?>
            </form>
        </section>

    </section>
</main>

<?php if ($puedeEditar): ?>
<?php /* El molde de la fila nueva. El marcador __i__ se reemplaza por el índice
         en gcAgregarFila(). Los name llevan índice explícito y no [], porque una
         casilla sin marcar no viaja y correría todos los índices siguientes. */ ?>
<?php if ($puedeEditar): ?>
<?php /* =========================================================
         REGISTRAR UNA COMPRA, PASO A PASO
         No guarda nada por su cuenta: al final llena las filas del formulario
         de la grilla y lo manda, que es el que sabe guardar.
         ========================================================= */ ?>
<?php /* =========================================================
         BUSCAR UN PAPEL

         El listado de arriba muestra compras; acá se muestran los papeles. Es
         la misma información dada vuelta: para llegar a una cotización no hay
         que acordarse primero de qué compra fue.
         ========================================================= */ ?>
<div class="gc-guiado-fondo" id="gcPapeles" aria-hidden="true">
    <div class="gc-guiado" role="dialog" aria-modal="true" aria-labelledby="gcPapelesTitulo" style="width:min(980px,100%)">

        <div class="gc-guiado-head">
            <h2 id="gcPapelesTitulo"><i class="fas fa-folder-open"></i> Papeles de las compras</h2>
            <button type="button" class="gc-guiado-cerrar" onclick="gcCerrarPapeles()" title="Cerrar (Esc)">&times;</button>
        </div>

        <div style="padding:14px 20px 0">
            <input type="text" class="form-control" id="gcPapelesBusca" autocomplete="off"
                   placeholder="Escribe un proveedor, un producto, una persona, un N° de cotización..."
                   oninput="gcFiltrarPapeles()">
            <p class="gc-paso-ayuda" style="margin:8px 0 0">
                Cada línea es un archivo guardado. Apriétala para abrirlo.
            </p>
            <div class="gc-papeles-tipos" id="gcPapelesTipos">
                <button type="button" class="activo" data-tipo="" onclick="gcTipoPapel(this)">Todos</button>
                <button type="button" data-tipo="cot" onclick="gcTipoPapel(this)">Cotizaciones</button>
                <button type="button" data-tipo="elegida" onclick="gcTipoPapel(this)">La que se compró</button>
                <button type="button" data-tipo="oc" onclick="gcTipoPapel(this)">Órdenes de compra</button>
                <button type="button" data-tipo="fac" onclick="gcTipoPapel(this)">Facturas</button>
            </div>
        </div>

        <div class="gc-guiado-cuerpo" style="padding-top:10px">
            <table class="gc-tabla-papeles">
                <thead>
                    <tr>
                        <th style="width:120px">Qué es</th>
                        <th style="width:20%">Proveedor</th>
                        <th>Qué se compró</th>
                        <th style="width:94px">Fecha</th>
                        <th style="width:15%">Para quién</th>
                        <th style="width:70px"></th>
                    </tr>
                </thead>
                <tbody id="gcPapelesCuerpo"></tbody>
            </table>
            <p class="gc-vacio" id="gcPapelesVacio" hidden>Ningún papel calza con lo que escribiste.</p>
        </div>

        <div class="gc-guiado-pie">
            <span class="gc-guiado-resumen" id="gcPapelesCuenta"></span>
            <span><button type="button" class="btn gray" onclick="gcCerrarPapeles()">Cerrar</button></span>
        </div>
    </div>
</div>
<div class="gc-guiado-fondo" id="gcGuiado" aria-hidden="true">
    <div class="gc-guiado" role="dialog" aria-modal="true" aria-labelledby="gcGuiadoTitulo">

        <div class="gc-guiado-head">
            <h2 id="gcGuiadoTitulo"><i class="fas fa-cart-plus"></i> Registrar una compra</h2>
            <button type="button" class="gc-guiado-cerrar" onclick="gcCerrarGuiado()" title="Cerrar (Esc)">&times;</button>
        </div>

        <div class="gc-guiado-cuerpo">

            <?php /* Paso 1. El PDF de la cotizacion llena casi todo, asi que va
                     primero y grande. Lo lee analizar_cotizacion.php, que ya
                     existia y estaba escondido en un enlace chico de la tabla. */ ?>
            <section class="gc-paso">
                <h3><span class="gc-paso-num">1</span> La cotización del proveedor</h3>
                <p class="gc-paso-ayuda">Sube el PDF y se llena casi todo solo: proveedor, número, fecha, productos y precios. Después revisas.</p>

                <label class="gc-soltar-cot" id="gcSoltarCot">
                    <input type="file" id="gcGuiadoCot" accept="application/pdf,.pdf" onchange="gcGuiadoLeerCot(this)">
                    <i class="fas fa-file-pdf"></i>
                    <b id="gcSoltarCotTexto">Elegir el PDF de la cotización</b>
                    <span>o sigue sin ella y escribe los datos a mano</span>
                </label>
                <p class="gc-aviso-cot" id="gcGuiadoAvisoCot" hidden></p>
            </section>

            <?php /* Paso 2. Los datos de la compra. Salen del PDF si se subio, y
                     si no se escriben aca. */ ?>
            <section class="gc-paso">
                <h3><span class="gc-paso-num">2</span> De quién y cuándo</h3>
                <div class="gc-guiado-grid">
                    <div>
                        <label for="gcgProveedor">Proveedor</label>
                        <input type="text" id="gcgProveedor" class="form-control" placeholder="Full Computer" maxlength="180">
                    </div>
                    <div>
                        <label for="gcgNumero">N° de cotización</label>
                        <input type="text" id="gcgNumero" class="form-control" placeholder="77.985" maxlength="60">
                    </div>
                    <div>
                        <label for="gcgFecha">Fecha de la compra</label>
                        <input type="date" id="gcgFecha" class="form-control">
                    </div>
                </div>
            </section>

            <?php /* Paso 3. Los productos. Una tarjeta por producto, porque una
                     cotizacion puede traer varios y cada uno es una compra. */ ?>
            <section class="gc-paso">
                <h3><span class="gc-paso-num">3</span> Qué se compró</h3>
                <p class="gc-paso-ayuda">Un bloque por producto. Si la cotización trae varios, aparecen todos y puedes sacar los que no se compraron.</p>
                <div id="gcgProductos"></div>
                <button type="button" class="gc-guiado-mas" onclick="gcgAgregarProducto()">
                    <i class="fas fa-plus"></i> Agregar otro producto
                </button>
            </section>

            <?php /* Paso 4. Los papeles que ya se tienen. La factura no se pide:
                     llega dias despues y se carga en el anexo. */ ?>
            <section class="gc-paso">
                <h3><span class="gc-paso-num">4</span> Papeles y decisión <span class="gc-opcional">opcional</span></h3>
                <div class="gc-guiado-grid">
                    <div>
                        <label>Orden de compra (PDF)</label>
                        <label class="gc-soltar-chico" id="gcSoltarOc">
                            <input type="file" id="gcGuiadoOc" accept="application/pdf,.pdf" onchange="gcGuiadoMarcarOc(this)">
                            <i class="fas fa-file-arrow-up"></i> <span id="gcSoltarOcTexto">Elegir el PDF</span>
                        </label>
                    </div>
                    <div class="gc-ancho">
                        <label for="gcgMotivo">¿Por qué se le compró a este proveedor?</label>
                        <input type="text" id="gcgMotivo" class="form-control" placeholder="Ej: el más barato de los tres." maxlength="1000">
                    </div>
                </div>
                <p class="gc-paso-ayuda">La factura no se pide acá porque llega después: se carga en el anexo de la compra.</p>
            </section>

            <?php /* Paso 5. Lo unico que se preguntaba en un dialogo aparte al
                     guardar. Acá va como casilla, marcada, que es lo que se
                     eligio en 14 de las ultimas 20 compras. */ ?>
            <section class="gc-paso">
                <h3><span class="gc-paso-num">5</span> Dónde queda</h3>
                <label class="gc-casilla">
                    <input type="checkbox" id="gcgBodega" checked>
                    <span>Cargar también al inventario de bodega</span>
                </label>
                <p class="gc-paso-ayuda">Desmárcalo si es un gasto que no entra al inventario, como un servicio.</p>
            </section>

        </div>

        <div class="gc-guiado-pie">
            <span class="gc-guiado-resumen" id="gcgResumen"></span>
            <span>
                <button type="button" class="btn gray" onclick="gcCerrarGuiado()">Cancelar</button>
                <button type="button" class="gc-btn-guardar" id="gcgRegistrar" onclick="gcgRegistrar()">
                    <i class="fas fa-check"></i> Registrar compra
                </button>
            </span>
        </div>
    </div>
</div>
<?php endif; ?>
<template id="gcMoldeFila">
    <tr class="gc-editando" data-id="0" data-nueva="1">
        <?php /* El campo oculto va DENTRO de la celda: un <input> suelto entre
                 <tr> y <td> el navegador lo saca de la tabla, y entonces al
                 quitar la fila quedaría enviándose sin sus columnas. */ ?>
        <td class="col-num">
            <input type="hidden" name="fila_id[__i__]" value="0">
            <i class="fas fa-pen" style="font-size:9px"></i>
        </td>
        <?php /* El botón lee la cotización en PDF y llena la fila sola. El mismo PDF
                 se queda en el input y al guardar se archiva como la cotización del
                 proveedor elegido, así no hay que volver a subirlo en el anexo. */ ?>
        <td class="cen gc-col-cot">
            <label class="gc-leer-cot" title="Elige el PDF de la cotización y esta fila se llena sola: proveedor, N° de cotización, producto, precio y fecha">
                <input type="file" name="fila_cotizacion[__i__]" accept="application/pdf,.pdf" onchange="gcLeerCotizacion(this)">
                <i class="fas fa-file-arrow-up"></i> <span>Subir</span>
            </label>
        </td>
        <td><input type="date" class="form-control gc-fecha-in" name="fila_fecha[__i__]" value="<?= h(date('Y-m-d')) ?>" required></td>
        <td><input type="text" class="form-control" name="fila_numero[__i__]" placeholder="COT-1001" maxlength="60"></td>
        <td><input type="text" class="form-control" name="fila_proveedor[__i__]" placeholder="Full computer" maxlength="180"></td>
        <td><input type="text" class="form-control gc-categoria" name="fila_categoria[__i__]" list="gcCategorias" placeholder="Notebook" maxlength="60"></td>
        <td><input type="text" class="form-control" name="fila_producto[__i__]" placeholder="Lenovo v14 16gb 500sd" maxlength="255" required></td>
        <td class="der"><input type="text" class="form-control gc-cant" name="fila_cantidad[__i__]" value="1" inputmode="numeric"></td>
        <td class="der"><input type="text" class="form-control gc-precio" name="fila_precio[__i__]" placeholder="759.900" inputmode="numeric" oninput="gcFormatearMiles(this)"></td>
        <?php /* Una etiqueta por persona: se busca, se aprieta y queda pegada con su
                 ✕. Si la compra es de 4 equipos para 4 personas, se agregan las
                 cuatro y el contador muestra "4 de 4". */ ?>
        <td>
            <div class="gc-chips" onclick="gcFocoEnPersonas(this, event)">
                <input type="text" class="gc-chips-busca" autocomplete="off"
                       placeholder="Buscar a quién va..."
                       oninput="gcBuscarGente(this)" onkeydown="gcTeclaEnPersonas(this, event)"
                       onblur="gcSalirDePersonas(this)">
                <span class="gc-chips-cuenta"></span>
                <input type="hidden" name="fila_usuario[__i__]" value="">
            </div>
        </td>
        <td class="cen">
            <?php /* Se puede cargar el anexo al tiro: guarda esta fila y vuelve
                     con su anexo abierto, sin tener que guardar aparte primero. */ ?>
            <button type="button" class="gc-anexo-btn" onclick="gcAnexoDeFilaEnEdicion(this)"
                    title="Cargar ahora las cotizaciones de esta compra">
                <i class="fas fa-scale-balanced"></i> <i class="fas fa-plus" style="font-size:8px"></i>
            </button>
        </td>
        <td>
            <div class="gc-acciones">
                <button type="button" class="gc-quitar-fila" onclick="gcQuitarFilaNueva(this)" title="Quitar esta fila">
                    <i class="fas fa-xmark"></i>
                </button>
            </div>
        </td>
    </tr>
</template>

<?php /* Sugerencias de categoría: es un datalist y no un select, para poder
         escribir cualquier otra sin quedar amarrado a la lista. */ ?>
<datalist id="gcCategorias">
    <?php foreach (categoriasGc() as $cat): ?>
        <option value="<?= h($cat) ?>"></option>
    <?php endforeach; ?>
</datalist>

<div class="gc-cot-aviso" id="gcCotAviso">
    <i class="fas fa-circle-info" id="gcCotAvisoIcono"></i>
    <span id="gcCotAvisoTexto"></span>
    <button type="button" onclick="gcCerrarCotAviso()" title="Cerrar">&times;</button>
</div>

<?php /* La lista que aparece al escribir el usuario final. Es una sola para toda
         la página: se mueve a la casilla en la que se está escribiendo. */ ?>
<div class="gc-busca-gente" id="gcBuscaGente"></div>

<?php endif; ?>

<?php /* =========================================================
         EL TABLERO DE COMPRAS POR HACER

         Lo que todavía no se compra: se anota acá y, cuando llega la
         cotización, se registra abajo en la grilla como compra de verdad.

         Es el mismo tablero de tareas de la portada y el mismo motor (el
         reloj, los estados, el borrado): lo único distinto son los rótulos.
         Vive en tablero_lib.php y las filas están en index_tareas con
         tipo = 'compra'.

         Se abre con el botón "Por comprar" de la cabecera, así la grilla no
         pierde alto mientras está cerrado.
         ========================================================= */ ?>
<div class="modal-backdrop" id="gcTableroCompras" aria-hidden="true">
    <div class="modal gc-modal-tablero" role="dialog" aria-modal="true" aria-labelledby="gcTableroTitulo" id="tablero-compras">
        <div class="modal-head">
            <h2 id="gcTableroTitulo">
                <i class="fas fa-cart-shopping"></i> Por comprar
                <span class="sub">Lo que falta comprar. Cuando llegue la cotización se registra abajo en la grilla.</span>
            </h2>
            <button type="button" class="modal-cerrar" onclick="gcCerrarTablero()" title="Cerrar">&times;</button>
        </div>

        <div class="modal-body">
            <form method="POST" class="task-add-form">
                <input type="hidden" name="task_action" value="add">
                <?php /* Esto es lo único que separa una compra de una tarea de la portada. */ ?>
                <input type="hidden" name="tipo_tarea" value="compra">
                <label class="task-campo task-campo-ancho">
                    <span>Qué hay que comprar</span>
                    <input type="text" name="titulo_tarea" class="campo-titulo" placeholder="Ej: 2 notebooks para Copiapó" maxlength="255" autocomplete="off" required oninput="mostrarBotonAgregar(this)">
                </label>
                <label class="task-campo">
                    <span>Para quién</span>
                    <input type="text" name="para_quien_tarea" placeholder="Persona, área o sucursal" maxlength="120" autocomplete="off">
                </label>
                <label class="task-campo task-campo-ancho">
                    <span>Detalle <small>opcional</small></span>
                    <input type="text" name="descripcion_tarea" placeholder="Marca, modelo, a quién se le pidió el precio" maxlength="1000" autocomplete="off">
                </label>
                <button type="submit" class="btn-agregar-tablero" title="Agregar a la lista de compras" hidden><i class="fas fa-plus"></i> Agregar</button>
            </form>

            <div class="tareas-scroll gc-tablero-scroll">
                <table class="tabla-tablero">
                    <thead>
                        <tr>
                            <?php /* En porcentajes que suman 100, como el resto del sistema: si
                                     una columna va en píxeles se queda con todo el espacio que
                                     sobra y aparece un hueco al medio.
                                     El Estado lleva 13% porque el rótulo más largo, "Orden
                                     solicitada", pide 123px con su flechita: medido en pantalla,
                                     no a ojo. */ ?>
                            <th class="col-num" style="width:3%;">#</th>
                            <th style="width:38%;">Compra</th>
                            <th style="width:15%;">Pedida por</th>
                            <th style="width:15%;">Para quién</th>
                            <th class="th-estado" style="width:13%;">Estado</th>
                            <th class="th-tiempo" style="width:12%;">Tiempo</th>
                            <th style="width:4%;"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                            /* Primero lo que se está cotizando, después lo que falta comprar
                               y al final lo ya comprado. */
                            $filasTablero = tableroEnOrden($compras_tablero);
                            $vacioTb = '<span class="vacio">—</span>';
                            $numTb = 0;
                        ?>
                        <?php if (!$filasTablero): ?>
                            <tr class="fila-vacia-tareas"><td colspan="7">No hay nada anotado. Escribe arriba qué hay que comprar y aprieta Agregar.</td></tr>
                        <?php else: ?>
                            <?php foreach ($filasTablero as $cmp): ?>
                                <?php
                                    $numTb++;
                                    $estadoTb = trim((string)($cmp['estado'] ?? 'por_hacer'));
                                    $descTb   = trim((string)($cmp['descripcion'] ?? ''));
                                    $pidioTb  = trim((string)($cmp['encargado'] ?? ''));
                                    $paraTb   = trim((string)($cmp['para_quien'] ?? ''));
                                    $segsTb   = max(0, (int)($cmp['segundos_totales'] ?? 0));
                                    $correTb  = (int)($cmp['reloj_corriendo'] ?? 0) === 1;
                                    $quedanTb = max(0, (int)($cmp['horas_restantes'] ?? 0));
                                ?>
                                <tr class="fila-tarea estado-<?= h($estadoTb) ?>"
                                    data-task-id="<?= (int)$cmp['id'] ?>"
                                    data-current-estado="<?= h($estadoTb) ?>"
                                    <?= $descTb !== '' ? 'data-descripcion="' . h($descTb) . '"' : '' ?>>
                                    <td class="col-num"><?= $numTb ?></td>
                                    <td class="col-tarea" title="<?= h($cmp['titulo'] ?? '') ?>">
                                        <b><?= h($cmp['titulo'] ?? '') ?></b>
                                        <?php if ($descTb !== ''): ?><i class="fas fa-note-sticky task-tiene-desc"></i><?php endif; ?>
                                        <?php if ($estadoTb === 'listo'): ?>
                                            <span class="aviso-borra"><?= $quedanTb > 0
                                                ? 'se borra en ' . $quedanTb . 'h'
                                                : 'se borra al recargar' ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td title="<?= h($pidioTb) ?>"><?= $pidioTb !== '' ? h($pidioTb) : $vacioTb ?></td>
                                    <td title="<?= h($paraTb) ?>"><?= $paraTb !== '' ? h($paraTb) : $vacioTb ?></td>
                                    <td class="col-estado">
                                        <?php /* Los estados de una compra. Mientras se cotiza y mientras se
                                                 espera la orden de compra el reloj corre; al quedar Comprada se
                                                 detiene. Cancelada también queda detenida.

                                                 El desplegable de verdad va escondido: con él trabaja el motor del
                                                 tablero (tablero_lib.php). Arriba se ve un botón nuestro, porque el
                                                 desplegable del navegador pinta la opción elegida de azul y eso no
                                                 se puede cambiar con CSS. */ ?>
                                        <div class="gc-estado">
                                            <select class="select-estado-tarea gc-estado-real" tabindex="-1" aria-hidden="true"
                                                    onchange="cambiarEstadoTareaDesdeGrilla(this)">
                                                <?php foreach (estadosCompraTablero() as $valEst => $etqEst): ?>
                                                    <option value="<?= h($valEst) ?>" <?= $estadoTb === $valEst ? 'selected' : '' ?>><?= h($etqEst) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="button" class="gc-estado-btn" onclick="gcAbrirEstado(this)"
                                                    title="Cambiar en qué va esta compra">
                                                <span class="gc-estado-texto"><?= h(estadosCompraTablero()[$estadoTb] ?? '') ?></span>
                                                <i class="fas fa-chevron-down"></i>
                                            </button>
                                        </div>
                                    </td>
                                    <td class="col-tiempo">
                                        <?php if ($segsTb > 0 || $correTb): ?>
                                            <span class="task-tiempo<?= $correTb ? ' corriendo' : '' ?>"
                                                  data-segundos="<?= $segsTb ?>"
                                                  data-corriendo="<?= $correTb ? '1' : '0' ?>"
                                                  title="<?= $correTb ? 'Corriendo: se detiene al sacarla de Cotizando' : 'Tiempo dedicado. Sigue contando al volver a Cotizando' ?>">
                                                <i class="fas fa-<?= $correTb ? 'stopwatch' : 'clock' ?>"></i>
                                                <b><?= h(tiempoTareaEnPalabras($segsTb)) ?></b>
                                            </span>
                                        <?php else: ?>
                                            <?= $vacioTb ?>
                                        <?php endif; ?>
                                    </td>
                                    <td class="col-borrar">
                                        <form method="POST" onsubmit="return confirm('¿Sacar esto de la lista de compras?');">
                                            <input type="hidden" name="task_action" value="delete">
                                            <input type="hidden" name="tipo_tarea" value="compra">
                                            <input type="hidden" name="id_tarea" value="<?= (int)$cmp['id'] ?>">
                                            <button type="submit" class="btn-borrar-tarea" title="Sacar de la lista"><i class="fas fa-trash"></i></button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="modal-pie">
            <button type="button" class="btn dark" onclick="gcCerrarTablero()">Cerrar</button>
        </div>
    </div>
</div>

<?php /* El anexo: su formulario va fuera del de la grilla, porque HTML no
         permite un <form> dentro de otro y este necesita subir archivos.

         El modal se dibuja también para quien solo puede mirar: la comparación
         y los PDF son justamente lo que hay que poder consultar. En ese caso
         las líneas salen como texto y el pie solo trae "Cerrar". */ ?>
<div class="modal-backdrop" id="gcModalAnexo" aria-hidden="true">
    <div class="modal">
        <div class="modal-head">
            <div>
                <h2><i class="fas fa-scale-balanced"></i> Anexo de la compra</h2>
                <span class="sub" id="gcAnexoSub"></span>
            </div>
            <div class="gc-head-derecha">
                <?php if ($puedeEditar): ?>
                    <?php /* Arriba y chico, igual que "Agregar compra" en el listado. */ ?>
                    <button type="button" class="gc-agregar admin-only" onclick="gcAgregarCotizacion()"
                            title="Las cotizaciones de los proveedores a los que no se les compró">
                        <i class="fas fa-plus"></i> Otro proveedor
                    </button>
                <?php endif; ?>
                <button type="button" class="modal-cerrar" onclick="gcCerrarAnexo()" title="Cerrar (Esc)">&times;</button>
            </div>
        </div>

        <form method="POST" enctype="multipart/form-data" id="gcFormAnexo" autocomplete="off"
              onsubmit="return gcValidarAnexo(event)" style="display:flex;flex-direction:column;min-height:0;">
            <input type="hidden" name="accion" value="guardar_anexo">
            <input type="hidden" name="compra_id" id="gcAnexoCompraId" value="">
            <input type="hidden" name="volver_q" value="<?= h($q) ?>">
            <input type="hidden" name="volver_desde" value="<?= h($desde) ?>">
            <input type="hidden" name="volver_hasta" value="<?= h($hasta) ?>">

            <div class="modal-body">
                <table class="gc-anexo-tabla">
                    <thead>
                        <tr>
                            <th style="width:70px" class="cen">Elegido</th>
                            <th>Proveedor</th>
                            <th style="width:130px">Nº cotización</th>
                            <th style="width:120px" class="der">Precio</th>
                            <th style="width:280px">Cotización (PDF)</th>
                            <?php if ($puedeEditar): ?><th style="width:40px"></th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody id="gcAnexoCuerpo"></tbody>
                </table>

                <p class="gc-nota gc-nota-alerta" id="gcAnexoAviso" style="display:none"></p>

                <?php /* Lo que cierra la compra: la orden de compra, la factura y
                         por qué se le compró a ese proveedor. */ ?>
                <div class="gc-cierre">
                    <div class="gc-cierre-linea">
                        <span class="gc-cierre-rotulo">OC</span>
                        <?php if ($puedeEditar): ?>
                            <label class="gc-subir" title="Subir el PDF de la orden de compra">
                                <i class="fas fa-paperclip"></i> Subir
                                <input type="file" name="archivo_oc" accept=".pdf,.jpg,.jpeg,.png"
                                       onchange="gcArchivoElegido(this, 'gcElegidoOc')" hidden>
                            </label>
                        <?php else: ?><span></span><?php endif; ?>
                        <span class="gc-cierre-archivo" id="gcArchivoOcActual"></span>
                        <span class="gc-elegido" id="gcElegidoOc"></span>
                    </div>
                    <div class="gc-cierre-linea">
                        <span class="gc-cierre-rotulo">Factura</span>
                        <?php if ($puedeEditar): ?>
                            <label class="gc-subir" title="Subir el PDF de la factura">
                                <i class="fas fa-paperclip"></i> Subir
                                <input type="file" name="archivo_factura" accept=".pdf,.jpg,.jpeg,.png"
                                       onchange="gcArchivoElegido(this, 'gcElegidoFactura')" hidden>
                            </label>
                        <?php else: ?><span></span><?php endif; ?>
                        <span class="gc-cierre-archivo" id="gcArchivoFacturaActual"></span>
                        <span class="gc-elegido" id="gcElegidoFactura"></span>
                    </div>
                    <div class="gc-cierre-linea">
                        <span class="gc-cierre-rotulo" title="¿Por qué se le compró a ese proveedor?">Motivo</span>
                        <textarea id="gcMotivo" name="motivo_eleccion" rows="2" maxlength="1000"
                                  placeholder="¿Por qué se le compró a ese proveedor? Ej: el más barato de los tres."
                                  <?= $puedeEditar ? '' : 'readonly' ?>></textarea>
                    </div>
                </div>
            </div>

            <div class="modal-pie">
                <?php /* La hoja que respalda la compra: se abre en otra pestaña y de ahí
                         se imprime o se guarda como PDF. Va acá porque es el resumen de
                         justamente lo que se está mirando: los proveedores comparados y
                         el motivo de la decisión. */ ?>
                <a class="gc-btn-pdf" id="gcVerComprobante" target="_blank" rel="noopener" href="#"
                   title="Hoja con los proveedores comparados, el motivo y los totales, lista para imprimir">
                    <i class="fas fa-file-pdf"></i> Exportar PDF
                </a>
                <?php if ($puedeEditar): ?>
                    <?php /* Los mismos botones del listado: guardar negro y cancelar
                             blanco, chicos, a la derecha. */ ?>
                    <div class="gc-guardar-zona">
                        <button type="submit" class="gc-btn-guardar">Guardar</button>
                        <button type="button" class="gc-btn-cancelar" onclick="gcCerrarAnexo()">Cancelar</button>
                    </div>
                <?php else: ?>
                    <div class="gc-guardar-zona">
                        <span class="gc-nota" style="margin:0">Solo lectura: no puedes modificar el anexo.</span>
                        <button type="button" class="gc-btn-cancelar" onclick="gcCerrarAnexo()">Cerrar</button>
                    </div>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<?php if ($puedeEditar): ?>
<?php /* Eliminar una compra: formulario suelto, también fuera del de la grilla. */ ?>
<form method="POST" id="gcFormEliminar" style="display:none">
    <input type="hidden" name="accion" value="eliminar_compra">
    <input type="hidden" name="id" id="gcEliminarId" value="">
    <input type="hidden" name="volver_q" value="<?= h($q) ?>">
    <input type="hidden" name="volver_desde" value="<?= h($desde) ?>">
    <input type="hidden" name="volver_hasta" value="<?= h($hasta) ?>">
</form>

<form method="POST" id="gcFormRecargar" style="display:none">
    <input type="hidden" name="accion" value="recargar_bodega">
    <input type="hidden" name="id" id="gcRecargarId" value="">
</form>
<?php endif; ?>

<script>
/* =========================================================
   Los anexos ya vienen con la página: abrir el modal no le
   pregunta nada al servidor.
   ========================================================= */
const GC_ANEXOS = <?= json_encode($anexos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const GC_COMPRAS = <?= json_encode(array_values(array_map(static function ($c) {
    return [
        'id' => (int)$c['id'],
        'producto' => (string)$c['producto'],
        'fecha' => (string)$c['fecha'],
        'cantidad' => (int)$c['cantidad'],
        /* Sirven para precargar la línea del proveedor al que se le compró. */
        'proveedor' => (string)($c['proveedor'] ?? ''),
        'numero' => (string)($c['numero_cotizacion'] ?? ''),
        'precio' => $c['precio_neto'] === null ? '' : (string)(int)round((float)$c['precio_neto']),
        /* El cierre de la compra, que se edita en el anexo. */
        'archivo_oc' => (string)($c['archivo_oc'] ?? ''),
        'archivo_factura' => (string)($c['archivo_factura'] ?? ''),
        'motivo' => (string)($c['motivo_eleccion'] ?? ''),
    ];
}, $compras)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
/* Cada archivo guardado como una linea, para el buscador de papeles. */
const GC_PAPELES = <?= json_encode($papelesTodos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
/* Las carpetas con sus archivos, para el explorador. */
let GC_CARPETAS = <?= json_encode($carpetas, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
/* Los usuarios activos, para elegir a quién corresponde cada carpeta. */
const GC_ACTIVOS = <?= json_encode($puedeEditar ? usuariosActivosCarpetas($pdo) : [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
/* Las sucursales, para lo que no es de una persona (la TV de una sucursal). */
const GC_SUCURSALES = <?= json_encode($puedeEditar ? sucursalesCarpetas($pdo) : [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const GC_PUEDE_EDITAR = <?= $puedeEditar ? 'true' : 'false' ?>;
/* Para reconocer al proveedor por el nombre del archivo cuando el PDF no lo dice. */
const GC_PROVEEDORES = <?= json_encode($proveedoresConocidos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
/* La gente del maestro, para buscarla en el campo del usuario final. */
const GC_GENTE = <?= json_encode($gentePorNombre, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const GC_TOPE_ARCHIVOS = <?= (int)ini_get('max_file_uploads') ?>;
/* Qué compras ya suman stock, para avisar si se las va a sacar del inventario. */
const GC_EN_BODEGA = <?= json_encode(array_values(array_map('intval', array_column(
    array_filter($compras, static fn($c) => (int)$c['cantidad_cargada_bodega'] > 0), 'id')))) ?>;

/* El índice de las filas nuevas solo sube: nunca se reutiliza, así las claves
   del POST no se pisan aunque se quiten filas del medio. */
let gcIdx = 1000;

function gcEsc(valor) {
    return String(valor === null || valor === undefined ? '' : valor)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
}

/* Para comparar nombres de proveedor sin que las tildes, las mayúsculas o los
   espacios de más los hagan parecer distintos. Mismo criterio que el PHP. */
function gcNormalizar(valor) {
    return String(valor === null || valor === undefined ? '' : valor)
        .toLowerCase()
        .normalize('NFD').replace(/[̀-ͯ]/g, '')
        .replace(/[^a-z0-9]+/g, ' ')
        .trim();
}

function gcMiles(valor) {
    const soloNumeros = String(valor === null || valor === undefined ? '' : valor).replace(/\D/g, '');
    if (soloNumeros === '') return '';
    return soloNumeros.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
}

function gcFormatearMiles(input) {
    if (!input) return;
    input.value = gcMiles(input.value);
    gcMarcarCambios();
}

function gcMarcarCambios() {
    const hay = document.querySelectorAll('#gcCuerpo tr.gc-editando').length > 0;
    const boton = document.getElementById('gcBtnGuardar');
    const cancelar = document.getElementById('gcBtnCancelar');
    const aviso = document.getElementById('gcAvisoCambios');
    if (boton) boton.disabled = !hay;
    if (cancelar) cancelar.disabled = !hay;
    if (aviso) aviso.classList.toggle('visible', hay);
    if (!hay) gcCerrarDestino();

    /* La columna de "Cotización" solo existe mientras se está ingresando. Se
       cambia antes de medir el ancho, porque ocupa lugar. */
    const tabla = document.querySelector('.gc-tabla');
    if (tabla) tabla.classList.toggle('gc-abierta', hay);
    gcAjustarDetalle();
}

/*
   Una fila abierta es más ancha que una guardada: la fecha comparte celda con el
   botón "Cotización". Si con eso la tabla ya no entra, se le pone tope al detalle
   para que no aparezca la barra al costado. Se mide de verdad en vez de suponer:
   en una pantalla ancha no se recorta nada.
*/
function gcAjustarDetalle() {
    const tabla = document.querySelector('.gc-tabla');
    const caja = document.querySelector('.table-wrap');
    if (!tabla || !caja) return;

    tabla.classList.remove('gc-detalle-corto');
    if (caja.scrollWidth > caja.clientWidth) tabla.classList.add('gc-detalle-corto');
}

/* ---------------------------------------------- el buscador, en vivo */

/*
   Esconde las filas que no calzan con lo escrito. Trabaja sobre lo que ya está
   en la página, así que responde en el momento. Las filas que se están editando
   nunca se esconden: si no, lo escrito desaparecería de la vista.
*/
function gcFiltrar(texto) {
    const buscado = gcNormalizar(texto);
    const cuerpo = document.getElementById('gcCuerpo');
    if (!cuerpo) return;

    let visibles = 0;
    cuerpo.querySelectorAll('tr').forEach(function (fila) {
        if (fila.classList.contains('gc-editando')) { visibles++; return; }
        const calza = buscado === '' || gcNormalizar(fila.textContent).includes(buscado);
        fila.style.display = calza ? '' : 'none';
        if (calza) visibles++;
    });

    /* La numeración de la izquierda se rehace para que no queden saltos. */
    let n = 0;
    cuerpo.querySelectorAll('tr').forEach(function (fila) {
        if (fila.style.display === 'none') return;
        const celda = fila.querySelector('.col-num');
        if (celda && !fila.classList.contains('gc-editando')) celda.textContent = ++n;
    });

    const limpiar = document.getElementById('gcLimpiarBusqueda');
    if (limpiar) limpiar.style.display = texto.trim() !== '' ? '' : 'none';

    /* Aviso cuando la búsqueda no encuentra nada. */
    let vacio = document.getElementById('gcSinResultados');
    if (visibles === 0) {
        if (!vacio) {
            vacio = document.createElement('div');
            vacio.id = 'gcSinResultados';
            vacio.className = 'gc-vacio';
            vacio.innerHTML = '<i class="fas fa-circle-info"></i> Ninguna compra calza con esa búsqueda.';
            const tabla = document.querySelector('.gc-principal .table-wrap');
            if (tabla) tabla.insertAdjacentElement('afterend', vacio);
        }
        vacio.style.display = '';
    } else if (vacio) {
        vacio.style.display = 'none';
    }
}

function gcLimpiarBusqueda() {
    const campo = document.getElementById('gcBuscar');
    if (!campo) return;
    campo.value = '';
    gcBuscarAhora('');
    campo.focus();
}

/* ---------------------------------------------- la grilla */

/* Saca una fila en blanco del molde. Con una fila de referencia la nueva queda
   justo debajo (para los productos que trae una misma cotización); sin ella,
   arriba de todo. Devuelve el <tr> creado. */
function gcNuevaFilaDesdeMolde(despuesDe) {
    const cuerpo = document.getElementById('gcCuerpo');
    const molde = document.getElementById('gcMoldeFila');
    if (!cuerpo || !molde) return null;

    const html = molde.innerHTML.replace(/__i__/g, gcIdx++);
    if (despuesDe) {
        despuesDe.insertAdjacentHTML('afterend', html);
        return despuesDe.nextElementSibling;
    }
    cuerpo.insertAdjacentHTML('afterbegin', html);
    return cuerpo.firstElementChild;
}

/* =========================================================
   REGISTRAR UNA COMPRA, PASO A PASO

   Esta ventana no guarda: junta los datos en palabras simples y al final los
   escribe en las filas del formulario de la grilla, que es el que sabe guardar
   (transacciones, inventario, dedup de PDF). Asi hay un solo camino de guardado
   y no dos que puedan quedar diciendo cosas distintas.
   ========================================================= */

/* =========================================================
   BUSCAR UN PAPEL

   El listado de arriba muestra compras y los papeles cuelgan de cada una: para
   llegar a una cotización había que acordarse primero de qué compra fue. Acá
   están todos como una lista y se filtra escribiendo cualquier cosa: el
   proveedor, el producto, la persona o el número de cotización.
   ========================================================= */

let gcTipoPapelActivo = '';

function gcAbrirPapeles() {
    const caja = document.getElementById('gcPapeles');
    if (!caja) return;
    document.getElementById('gcPapelesBusca').value = '';
    gcTipoPapelActivo = '';
    document.querySelectorAll('#gcPapelesTipos button').forEach(function (b) {
        b.classList.toggle('activo', b.dataset.tipo === '');
    });
    gcFiltrarPapeles();
    caja.classList.add('abierto');
    caja.setAttribute('aria-hidden', 'false');
    document.getElementById('gcPapelesBusca').focus();
}

function gcCerrarPapeles() {
    const caja = document.getElementById('gcPapeles');
    if (!caja) return;
    caja.classList.remove('abierto');
    caja.setAttribute('aria-hidden', 'true');
}

/* ==========================================================================
   LAS CARPETAS DE COMPRAS

   La página se ve como el explorador de Windows: una carpeta por compra, con
   su nombre y a quién corresponde. Se abre y adentro están los documentos.
   Nada de precios ni formularios: es el respaldo de COMPRAS FINALIZADAS.

   Subir: se elige (o se arrastra) COMPRAS FINALIZADAS entera, o una carpeta
   suelta. Cada subcarpeta queda como una carpeta con el mismo nombre. Si se
   vuelve a subir, lo que ya estaba no se manda de nuevo: se compara la huella
   (sha1) de cada archivo con la de los que ya tiene esa carpeta.
   ========================================================================== */
let gcVistaActual = 'carpetas';
let gcExpAbierta = null;     // id de la carpeta abierta, o null en la vista de todas
let gcExpBusca = '';
let gcExpSubiendo = false;
const GC_EXP_IGNORAR = /^(desktop\.ini|thumbs\.db|\.ds_store)$|^~\$|^\./i;

/* ---------- Las dos vistas de la página ---------- */
function gcVista(v) {
    gcVistaActual = v === 'tabla' ? 'tabla' : 'carpetas';
    const sec = document.getElementById('gcPrincipal');
    if (sec) sec.dataset.vista = gcVistaActual;
    try { localStorage.setItem('gcVista', gcVistaActual); } catch (e) { /* sin memoria del navegador */ }
    document.querySelectorAll('.gc-vistas button').forEach(function (b) {
        b.classList.toggle('activa', b.dataset.vista === gcVistaActual);
    });
    const campo = document.getElementById('gcBuscar');
    if (campo) {
        campo.placeholder = gcVistaActual === 'carpetas' ? 'Buscar carpeta, persona o archivo...' : 'Buscar compra...';
        gcBuscarAhora(campo.value);
    }
}

/* El buscador de arriba busca en lo que se está viendo. */
function gcBuscarAhora(texto) {
    if (gcVistaActual === 'carpetas') {
        gcExpBusca = String(texto || '');
        const limpiar = document.getElementById('gcLimpiarBusqueda');
        if (limpiar) limpiar.style.display = gcExpBusca.trim() !== '' ? '' : 'none';
        if (gcExpBusca.trim() !== '') gcExpAbierta = null;
        gcExpPintar();
    } else {
        gcFiltrar(texto);
    }
}

function gcExpCarpeta(id) {
    return GC_CARPETAS.find(function (c) { return Number(c.id) === Number(id); }) || null;
}

/* ---------- Pintar ---------- */
function gcExpPintar() {
    if (gcExpAbierta !== null && gcExpCarpeta(gcExpAbierta)) gcExpPintarCarpeta();
    else { gcExpAbierta = null; gcExpPintarTodas(); }
}

/* Las personas ya elegidas de una carpeta, y cuántos puestos faltan. */
function gcExpElegidas(c) { return (c.personas || []).filter(Boolean); }
function gcExpFaltan(c) { return (c.personas || []).filter(function (p) { return !p; }).length; }

function gcExpPintarTodas() {
    const zona = document.getElementById('gcExpZona');
    const busca = gcSinTildes(gcExpBusca);
    document.getElementById('gcExpRuta').innerHTML = '<i class="fas fa-folder-tree"></i> Carpetas de compras';

    if (!GC_CARPETAS.length) {
        document.getElementById('gcExpCuenta').textContent = '';
        zona.innerHTML =
            '<div class="gc-exp-vacio">' +
                '<i class="fas fa-folder-open"></i>' +
                'Todavía no hay carpetas.<br>' +
                (GC_PUEDE_EDITAR
                    ? '<b>Arrastra aquí la carpeta COMPRAS FINALIZADAS</b> o aprieta ' +
                      '<button type="button" class="btn yellow sm" onclick="gcExpElegirCarpetas()"><i class="fas fa-folder-plus"></i> Subir carpetas</button>'
                    : '') +
            '</div>';
        return;
    }

    let visibles = 0;
    const tiles = GC_CARPETAS.map(function (c) {
        const elegidas = gcExpElegidas(c);
        const faltan = gcExpFaltan(c);
        let calzanArchivos = 0;
        if (busca !== '') {
            const deLaGente = elegidas.map(function (p) { return p.nombre + ' ' + p.detalle; }).join(' ');
            const enCarpeta = gcSinTildes(c.nombre + ' ' + deLaGente + ' ' + (c.suelto || '')).indexOf(busca) !== -1;
            calzanArchivos = c.archivos.filter(function (a) { return gcSinTildes(a.nombre).indexOf(busca) !== -1; }).length;
            if (!enCarpeta && calzanArchivos === 0) return '';
        }
        visibles++;
        /* Uno: su nombre (persona o sucursal). Varios: cuántas personas y cuántas
           sucursales, y cuántos faltan por elegir. */
        let quien;
        if (c.cantidad === 1) {
            quien = elegidas.length
                ? '<span class="quien" title="' + gcEsc(elegidas[0].nombre + (elegidas[0].detalle ? ' · ' + elegidas[0].detalle : '')) + '">' +
                  gcExpIconoPuesto(elegidas[0]) + ' ' + gcEsc(elegidas[0].nombre) + '</span>'
                : '<span class="quien sin">sin asignar</span>';
        } else {
            const nSuc = elegidas.filter(function (p) { return p.tipo === 'sucursal'; }).length;
            const nPer = elegidas.length - nSuc;
            const partes = [];
            if (nPer) partes.push(nPer + (nPer === 1 ? ' persona' : ' personas'));
            if (nSuc) partes.push(nSuc + (nSuc === 1 ? ' sucursal' : ' sucursales'));
            quien = (partes.length
                    ? '<span class="quien" title="' + gcEsc(elegidas.map(function (p) { return p.nombre; }).join(', ')) + '"><i class="fas fa-users"></i> ' + partes.join(' · ') + '</span>'
                    : '') +
                    (faltan ? '<span class="quien sin">' + (faltan === c.cantidad ? 'sin asignar' : 'faltan ' + faltan) + '</span>' : '');
        }
        return '<button type="button" class="gc-exp-tile" onclick="gcExpAbrir(' + c.id + ')" title="' + gcEsc(c.nombre) + '">' +
            '<i class="fas fa-folder"></i>' +
            '<span class="nombre">' + gcEsc(c.nombre) + '</span>' +
            quien +
            gcExpMontoTile(c) +
            '<span class="cuantos">' + c.archivos.length + (c.archivos.length === 1 ? ' archivo' : ' archivos') + '</span>' +
            (calzanArchivos ? '<span class="calza">' + calzanArchivos + (calzanArchivos === 1 ? ' archivo coincide' : ' archivos coinciden') + '</span>' : '') +
            '</button>';
    }).join('');

    document.getElementById('gcExpCuenta').textContent = visibles === GC_CARPETAS.length
        ? GC_CARPETAS.length + (GC_CARPETAS.length === 1 ? ' carpeta' : ' carpetas')
        : visibles + ' de ' + GC_CARPETAS.length + ' carpetas';

    zona.innerHTML = visibles
        ? '<div class="gc-exp-tiles">' + tiles + '</div>'
        : '<p class="gc-exp-nada"><i class="fas fa-circle-info"></i> Ninguna carpeta calza con eso.</p>';
}

function gcExpAbrir(id) {
    gcExpAbierta = Number(id);
    gcExpPintar();
    const sec = document.getElementById('gcPrincipal');
    if (sec) sec.scrollIntoView({ block: 'start', behavior: 'smooth' });
}

function gcExpVolver() {
    gcExpAbierta = null;
    gcExpPintar();
}

/* El ícono de cada archivo, según lo que es. */
function gcExpIcono(nombre) {
    const ext = (String(nombre).split('.').pop() || '').toLowerCase();
    if (ext === 'pdf') return '<i class="fas fa-file-pdf ico-pdf"></i>';
    if (['xlsx', 'xlsm', 'xls', 'csv'].indexOf(ext) !== -1) return '<i class="fas fa-file-excel ico-xls"></i>';
    if (['docx', 'doc'].indexOf(ext) !== -1) return '<i class="fas fa-file-word ico-doc"></i>';
    if (['jpg', 'jpeg', 'png', 'gif', 'webp'].indexOf(ext) !== -1) return '<i class="fas fa-file-image ico-otro"></i>';
    if (['zip', 'rar', '7z'].indexOf(ext) !== -1) return '<i class="fas fa-file-zipper ico-otro"></i>';
    if (['msg', 'eml'].indexOf(ext) !== -1) return '<i class="fas fa-envelope ico-otro"></i>';
    return '<i class="fas fa-file-lines ico-otro"></i>';
}

function gcExpTamano(b) {
    b = Number(b) || 0;
    if (b < 1024) return b + ' B';
    if (b < 1048576) return Math.round(b / 1024) + ' KB';
    return (b / 1048576).toFixed(1).replace('.', ',') + ' MB';
}

function gcExpPintarCarpeta() {
    const c = gcExpCarpeta(gcExpAbierta);
    const zona = document.getElementById('gcExpZona');
    document.getElementById('gcExpRuta').innerHTML =
        '<button type="button" class="gc-exp-volver" onclick="gcExpVolver()"><i class="fas fa-arrow-left"></i> Todas las carpetas</button>' +
        '<span class="gc-exp-sep">/</span> <span class="gc-exp-ruta-nombre">' + gcEsc(c.nombre) + '</span>';
    document.getElementById('gcExpCuenta').textContent = c.archivos.length + (c.archivos.length === 1 ? ' archivo' : ' archivos');

    /* El nombre va en grande, como título; quien puede editar lo cambia ahí
       mismo (se ve como texto hasta que se pasa el mouse o se hace clic). */
    const titulo = GC_PUEDE_EDITAR
        ? '<input class="gc-exp-nombre" id="gcExpNombre" value="' + gcEsc(c.nombre) + '" maxlength="200"' +
          ' title="Clic para cambiar el nombre de la carpeta" onchange="gcExpGuardar()">'
        : '<h3 class="gc-exp-nombre">' + gcEsc(c.nombre) + '</h3>';
    const sub = c.archivos.length + (c.archivos.length === 1 ? ' archivo' : ' archivos') +
        (c.creada ? ' · creada el ' + gcFechaCorta(c.creada) : '');

    const filas = c.archivos.map(function (a) {
        return '<tr>' +
            '<td><a href="descargar_gestion_compra.php?archivo=' + a.id + '" target="_blank" rel="noopener">' +
                gcExpIcono(a.nombre) + ' <span>' + gcEsc(a.nombre) + '</span></a></td>' +
            '<td class="der">' + gcExpTamano(a.bytes) + '</td>' +
            '<td>' + gcEsc(gcFechaCorta(a.fecha)) + '</td>' +
            (GC_PUEDE_EDITAR
                ? '<td class="der"><button type="button" class="gc-exp-quitar" onclick="gcExpQuitarArchivo(' + a.id + ')" title="Mandar este archivo a la papelera">Quitar</button></td>'
                : '') +
            '</tr>';
    }).join('');

    zona.innerHTML =
        '<div class="gc-exp-cab">' +
            '<i class="fas fa-folder-open"></i>' +
            '<div class="gc-exp-titulo">' + titulo +
                '<span class="gc-exp-sub">' + gcEsc(sub) + ' <span class="gc-exp-guardado" id="gcExpGuardado"></span></span>' +
            '</div>' +
            (GC_PUEDE_EDITAR
                ? '<div class="gc-exp-acciones">' +
                    '<button type="button" class="btn yellow sm" onclick="gcExpElegirArchivos()"><i class="fas fa-file-circle-plus"></i> Agregar archivos</button>' +
                    '<button type="button" class="btn red sm" onclick="gcExpBorrarCarpeta()"><i class="fas fa-trash"></i> Eliminar carpeta</button>' +
                  '</div>'
                : '') +
        '</div>' +
        gcExpBloquePersonas(c) +
        gcExpBloqueValores(c) +
        (c.archivos.length
            ? '<table class="gc-exp-archivos"><thead><tr><th>Archivo</th><th class="der" style="width:90px">Tamaño</th>' +
              '<th style="width:110px">Subido</th>' + (GC_PUEDE_EDITAR ? '<th style="width:80px"></th>' : '') + '</tr></thead>' +
              '<tbody>' + filas + '</tbody></table>'
            : '<p class="gc-exp-nada"><i class="fas fa-circle-info"></i> La carpeta está vacía.</p>') +
        (GC_PUEDE_EDITAR ? '<p class="gc-exp-pista"><i class="fas fa-hand-pointer"></i> También puedes arrastrar archivos aquí para agregarlos a esta carpeta.</p>' : '');
}

/* ---------- El nombre de la carpeta ---------- */
function gcExpGuardar() {
    const c = gcExpCarpeta(gcExpAbierta);
    if (!c) return;
    const campo = document.getElementById('gcExpNombre');
    const nombre = campo.value.trim();
    if (nombre === '') { alert('La carpeta necesita un nombre.'); campo.value = c.nombre; return; }
    if (nombre === c.nombre) return;

    const d = new FormData();
    d.append('accion', 'carp_renombrar');
    d.append('id', String(c.id));
    d.append('nombre', nombre);
    gcExpPedir(d).then(function () {
        c.nombre = nombre;
        document.querySelector('#gcExpRuta .gc-exp-ruta-nombre').textContent = nombre;
        gcExpGuardado();
    }).catch(function (err) {
        alert(err.message);
        campo.value = c.nombre;
    });
}

function gcExpGuardado() {
    const aviso = document.getElementById('gcExpGuardado');
    if (!aviso) return;
    aviso.textContent = '✓ Guardado';
    setTimeout(function () { aviso.textContent = ''; }, 2500);
}

/* ---------- Las personas de la compra: se eligen de los usuarios activos ----------
   No es texto libre: cada persona se elige del maestro y queda enlazada a su
   RUT. Por eso después, en la ficha de cada una en Usuarios (y en su Vista
   Conectada), aparece esta compra. Una compra puede ser para varias personas:
   se dice cuántas y aparece un puesto por cada una. */
let gcExpPersonaMarcada = -1;
let gcExpPuestoAbierto = -1;

function gcExpBloquePersonas(c) {
    const faltan = gcExpFaltan(c);
    const estado = faltan
        ? '<span class="gc-exp-faltan">' + (faltan === c.cantidad ? 'sin asignar' : 'faltan ' + faltan) + '</span>'
        : '<span class="gc-exp-completa"><i class="fas fa-check"></i> completa</span>';
    /* El número con − y +: cuántas personas son. Escribirlo también sirve. */
    const cantidad = GC_PUEDE_EDITAR
        ? '<div class="gc-exp-stepper" title="¿Para cuántas personas o sucursales es esta compra?">' +
              '<button type="button" onclick="gcExpCantidadPaso(-1)" aria-label="Una persona menos">−</button>' +
              '<input type="number" id="gcExpCantidad" min="1" max="60" value="' + c.cantidad + '" onchange="gcExpCantidad(this)">' +
              '<button type="button" onclick="gcExpCantidadPaso(1)" aria-label="Una persona más">+</button>' +
          '</div>'
        : '<b class="gc-exp-pregunta">' + c.cantidad + '</b>';
    const puestos = c.personas.map(function (p, i) {
        return '<div class="gc-exp-puesto"><span class="gc-exp-puesto-n">' + (i + 1) + '</span>' +
            (GC_PUEDE_EDITAR
                ? gcExpSelectorPersona(c, i)
                : '<span class="gc-exp-persona-fija">' + (p ? '<b>' + gcEsc(p.nombre) + '</b>' + (p.detalle ? '<small>' + gcEsc(p.detalle) + '</small>' : '') : '<em>sin asignar</em>') + '</span>') +
            '</div>';
    }).join('');
    return '<div class="gc-exp-personas" id="gcExpPersonas">' +
        '<div class="gc-exp-personas-titulo"><span class="gc-exp-personas-rotulo"><i class="fas fa-users"></i> Para quién es la compra</span>' +
            cantidad + estado +
        '</div>' +
        '<div class="gc-exp-personas-grilla">' + puestos + '</div>' +
    '</div>';
}

/* − y +: cambian el número y guardan igual que escribirlo. */
function gcExpCantidadPaso(paso) {
    const campo = document.getElementById('gcExpCantidad');
    if (!campo) return;
    campo.value = Math.max(1, Math.min(60, (parseInt(campo.value, 10) || 1) + paso));
    gcExpCantidad(campo);
}

function gcExpRepintarPersonas(c) {
    const caja = document.getElementById('gcExpPersonas');
    if (caja) caja.outerHTML = gcExpBloquePersonas(c);
}

/* El ícono de un puesto: un edificio si es sucursal, una persona si no. */
function gcExpIconoPuesto(p) {
    return p && p.tipo === 'sucursal' ? '<i class="fas fa-building"></i>' : '<i class="fas fa-user"></i>';
}

function gcExpSelectorPersona(c, i) {
    const p = c.personas[i];
    /* Lo que se escribió a mano antes del enlace y no calzó con nadie: queda como
       pista en la persona 1. */
    const suelto = (i === 0 && !p && c.suelto) ? c.suelto : '';
    const elegida = p
        ? '<span class="gc-exp-persona-nombre">' + gcEsc(p.nombre) + '</span>' + (p.detalle ? '<small>' + gcEsc(p.detalle) + '</small>' : '')
        : (suelto
            ? '<span class="gc-exp-persona-nombre gc-exp-persona-suelta">' + gcEsc(suelto) + '</span><small>No está enlazado: elige a la persona</small>'
            : '<span class="gc-exp-persona-nombre gc-exp-persona-vacia">Elegir persona o sucursal…</span>');
    return '<div class="gc-exp-persona" id="gcExpPersona' + i + '">' +
        '<button type="button" class="gc-exp-persona-actual" onclick="gcExpPersonaAbrir(' + i + ')">' +
            gcExpIconoPuesto(p) + '<span class="gc-exp-persona-texto">' + elegida + '</span><i class="fas fa-chevron-down"></i>' +
        '</button>' +
        '<div class="gc-exp-persona-lista" id="gcExpPersonaLista' + i + '" hidden>' +
            '<input type="search" class="form-control" id="gcExpPersonaBusca' + i + '" placeholder="Escribe una sucursal o el nombre de una persona…"' +
            ' autocomplete="off" oninput="gcExpPersonaFiltrar(' + i + ')" onkeydown="gcExpPersonaTecla(event, ' + i + ')">' +
            '<div class="gc-exp-persona-opciones" id="gcExpPersonaOpciones' + i + '"></div>' +
        '</div>' +
    '</div>';
}

function gcExpPersonaAbrir(i) {
    const abierto = gcExpPuestoAbierto;
    gcExpPersonaCerrar();
    if (abierto === i) return;
    const lista = document.getElementById('gcExpPersonaLista' + i);
    if (!lista) return;
    lista.hidden = false;
    gcExpPuestoAbierto = i;
    const busca = document.getElementById('gcExpPersonaBusca' + i);
    busca.value = '';
    gcExpPersonaFiltrar(i);
    busca.focus();
}

function gcExpPersonaCerrar() {
    if (gcExpPuestoAbierto < 0) return;
    const lista = document.getElementById('gcExpPersonaLista' + gcExpPuestoAbierto);
    if (lista) lista.hidden = true;
    gcExpPuestoAbierto = -1;
}

/* Primero los que empiezan con lo escrito, después los que lo contienen en el
   nombre, el cargo, el área o la sucursal. Los que ya están en otro puesto de
   la misma compra salen apagados: una persona va una sola vez. */
function gcExpPersonaFiltrar(i) {
    const c = gcExpCarpeta(gcExpAbierta);
    if (!c) return;
    const busca = gcSinTildes(document.getElementById('gcExpPersonaBusca' + i).value);
    const enOtro = {};
    c.personas.forEach(function (p, j) { if (p && p.rut && j !== i) enOtro[p.rut] = j + 1; });
    /* Las sucursales que calzan con lo escrito, arriba. Se pueden repetir. */
    const sucursales = GC_SUCURSALES.filter(function (s) { return busca === '' || gcSinTildes(s).indexOf(busca) !== -1; });
    const empiezan = [], contienen = [];
    GC_ACTIVOS.forEach(function (p) {
        const nombre = gcSinTildes(p.nombre);
        if (busca === '' || nombre.indexOf(busca) === 0) empiezan.push(p);
        else if ((nombre + ' ' + gcSinTildes(p.detalle)).indexOf(busca) !== -1) contienen.push(p);
    });
    const halladas = empiezan.concat(contienen);
    const tope = 150;
    const actual = c.personas[i];
    let html = actual ? '<button type="button" class="gc-exp-persona-quitar" data-rut="" data-sucursal="" onclick="gcExpAsignar(' + i + ', \'\', \'\')">' +
                        '<i class="fas fa-user-slash"></i> Dejar sin asignar</button>' : '';
    if (sucursales.length) {
        html += '<div class="gc-exp-persona-grupo"><i class="fas fa-building"></i> Sucursales</div>' +
            sucursales.map(function (s) {
                const esta = actual && actual.tipo === 'sucursal' && actual.sucursal === s;
                return '<button type="button" class="gc-exp-opcion-sucursal' + (esta ? ' actual' : '') + '" data-rut="" data-sucursal="' + gcEsc(s) + '"' +
                       ' onclick="gcExpAsignar(' + i + ', \'\', this.dataset.sucursal)"><b>' + gcEsc(s) + '</b><small>Sucursal</small></button>';
            }).join('');
    }
    if (halladas.length) html += '<div class="gc-exp-persona-grupo"><i class="fas fa-user"></i> Personas</div>';
    html += halladas.slice(0, tope).map(function (p) {
        const usada = enOtro[p.rut];
        const esta = actual && String(actual.rut) === String(p.rut);
        return '<button type="button" class="' + (esta ? 'actual' : '') + (usada ? ' usada' : '') + '" data-rut="' + gcEsc(p.rut) + '" data-sucursal=""' +
               (usada ? ' disabled title="Ya está como persona ' + usada + '"' : ' onclick="gcExpAsignar(' + i + ', this.dataset.rut, \'\')"') + '>' +
               '<b>' + gcEsc(p.nombre) + '</b>' +
               '<small>' + gcEsc(p.detalle) + (usada ? ' · ya está como persona ' + usada : '') + '</small></button>';
    }).join('');
    if (!halladas.length && !sucursales.length) html += '<div class="gc-exp-persona-nada">No hay ninguna sucursal ni persona activa con ese nombre.</div>';
    else if (halladas.length > tope) html += '<div class="gc-exp-persona-nada">Hay ' + (halladas.length - tope) + ' más: escribe para acotar.</div>';
    document.getElementById('gcExpPersonaOpciones' + i).innerHTML = html;
    gcExpPersonaMarcada = -1;
}

/* Flechas para recorrer, Enter para elegir, Esc para cerrar. */
function gcExpPersonaTecla(e, i) {
    const opciones = Array.from(document.querySelectorAll('#gcExpPersonaOpciones' + i + ' button:not([disabled])'));
    if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); gcExpPersonaCerrar(); return; }
    if (!opciones.length) return;
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        gcExpPersonaMarcada += e.key === 'ArrowDown' ? 1 : -1;
        if (gcExpPersonaMarcada < 0) gcExpPersonaMarcada = opciones.length - 1;
        if (gcExpPersonaMarcada >= opciones.length) gcExpPersonaMarcada = 0;
        opciones.forEach(function (o, k) { o.classList.toggle('marcado', k === gcExpPersonaMarcada); });
        opciones[gcExpPersonaMarcada].scrollIntoView({ block: 'nearest' });
    } else if (e.key === 'Enter') {
        e.preventDefault();
        const o = opciones[gcExpPersonaMarcada >= 0 ? gcExpPersonaMarcada : (opciones[0].classList.contains('gc-exp-persona-quitar') && opciones[1] ? 1 : 0)];
        if (o) gcExpAsignar(i, o.dataset.rut || '', o.dataset.sucursal || '');
    }
}

function gcExpAsignar(i, rut, sucursal) {
    const c = gcExpCarpeta(gcExpAbierta);
    if (!c) return;
    gcExpPersonaCerrar();
    const d = new FormData();
    d.append('accion', 'carp_persona');
    d.append('id', String(c.id));
    d.append('posicion', String(i));
    d.append('rut', String(rut || ''));
    d.append('sucursal', String(sucursal || ''));
    gcExpPedir(d).then(function (r) {
        c.personas[i] = (r.persona.rut || r.persona.sucursal) ? r.persona : null;
        if (i === 0 && r.persona.rut) c.suelto = '';
        gcExpRepintarPersonas(c);
        gcExpGuardado();
    }).catch(function (err) { alert(err.message); });
}

/* Cambiar para cuántas personas es. Si se baja y en los puestos que sobran hay
   gente, se pregunta antes: esas personas dejan de estar en la compra. */
function gcExpCantidad(campo) {
    const c = gcExpCarpeta(gcExpAbierta);
    if (!c) return;
    let n = parseInt(campo.value, 10);
    if (!n || n < 1) n = 1;
    if (n > 60) n = 60;
    campo.value = n;
    if (n === c.cantidad) return;
    const salen = c.personas.slice(n).filter(Boolean);
    if (salen.length && !confirm('Al dejarla para ' + n + (n === 1 ? ' persona' : ' personas') + ' salen de la compra:\n\n' +
            salen.map(function (p) { return '· ' + p.nombre; }).join('\n') + '\n\n¿Seguir?')) {
        campo.value = c.cantidad;
        return;
    }
    const d = new FormData();
    d.append('accion', 'carp_cantidad');
    d.append('id', String(c.id));
    d.append('cantidad', String(n));
    gcExpPedir(d).then(function (r) {
        const antes = c.personas;
        c.cantidad = r.cantidad;
        c.personas = [];
        for (let k = 0; k < r.cantidad; k++) c.personas.push(antes[k] || null);
        gcExpRepintarPersonas(c);
        gcExpGuardado();
    }).catch(function (err) { alert(err.message); campo.value = c.cantidad; });
}

/* Un clic afuera cierra la lista abierta. */
document.addEventListener('click', function (e) {
    if (gcExpPuestoAbierto < 0) return;
    const caja = document.getElementById('gcExpPersona' + gcExpPuestoAbierto);
    if (caja && !caja.contains(e.target)) gcExpPersonaCerrar();
});

function gcExpQuitarArchivo(idArchivo) {
    const c = gcExpCarpeta(gcExpAbierta);
    const a = c && c.archivos.find(function (x) { return Number(x.id) === Number(idArchivo); });
    if (!a || !confirm('¿Mandar "' + a.nombre + '" a la papelera?\n\nSe puede recuperar desde la Papelera.')) return;
    const d = new FormData();
    d.append('accion', 'carp_quitar_archivo');
    d.append('id', String(idArchivo));
    gcExpPedir(d).then(function (r) {
        c.archivos = c.archivos.filter(function (x) { return Number(x.id) !== Number(idArchivo); });
        if (r && r.valores) Object.assign(c, r.valores);
        gcExpPintar();
    }).catch(function (err) { alert(err.message); });
}

/* =========================================================
   CUÁNDO Y CUÁNTO: LA FECHA Y EL MONTO DE LA COMPRA
   Se leen solos de la factura en PDF de la carpeta. Si no hay una legible (una
   OC escaneada, una boleta), se escriben a mano en la caja "Compra".
   ========================================================= */
function gcPesosCl(n) {
    if (n === null || n === undefined || n === '') return '';
    return '$ ' + Math.round(Number(n)).toLocaleString('es-CL');
}
const GC_MESES_NOMBRE = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
function gcMesCorto(fecha) {
    const m = /^(\d{4})-(\d{2})/.exec(String(fecha || ''));
    return m ? GC_MESES_NOMBRE[Number(m[2]) - 1].substring(0, 3) + ' ' + m[1] : '';
}

/* En la grilla: el neto y el mes, o "sin monto". */
function gcExpMontoTile(c) {
    if (c.neto) return '<span class="monto" title="Neto según ' + (c.origen === 'mano' ? 'lo escrito a mano' : 'la factura') + '">' +
                       gcPesosCl(c.neto) + (c.fecha_compra ? ' · ' + gcMesCorto(c.fecha_compra) : '') + '</span>';
    return '<span class="quien sin" title="No hay factura legible: ábrela y escribe la fecha y el monto">sin monto</span>';
}

function gcExpBloqueValores(c) {
    const origen = c.origen === 'factura'
        ? '<span class="gc-val-origen ok"><i class="fas fa-file-invoice-dollar"></i> Leído de la factura' + (c.facturas ? ' N° ' + gcEsc(c.facturas) : '') + '</span>'
        : (c.origen === 'mano'
            ? '<span class="gc-val-origen mano"><i class="fas fa-pen"></i> Escrito a mano' +
              (GC_PUEDE_EDITAR ? ' · <button type="button" onclick="gcExpLeerFactura()">volver a leer la factura</button>' : '') + '</span>'
            : '<span class="gc-val-origen falta"><i class="fas fa-circle-exclamation"></i> No hay factura legible: escribe la fecha y el monto neto</span>');
    const iva = (c.neto && c.total) ? c.total - c.neto : null;
    if (!GC_PUEDE_EDITAR) {
        return '<div class="gc-val"><div class="gc-val-titulo"><span><i class="fas fa-receipt"></i> Compra</span>' + origen + '</div>' +
            '<div class="gc-val-fila"><div><small>Fecha</small><b>' + gcEsc(c.fecha_compra ? gcFechaCorta(c.fecha_compra) : '—') + '</b></div>' +
            '<div><small>Proveedor</small><b>' + gcEsc(c.proveedor || '—') + '</b></div>' +
            '<div><small>N° OC</small><b>' + gcEsc(c.oc || '—') + '</b></div>' +
            '<div><small>Neto</small><b>' + (gcPesosCl(c.neto) || '—') + '</b></div>' +
            '<div><small>Total</small><b>' + (gcPesosCl(c.total) || '—') + '</b></div></div></div>';
    }
    return '<div class="gc-val">' +
        '<div class="gc-val-titulo"><span><i class="fas fa-receipt"></i> Compra</span>' + origen + '</div>' +
        '<div class="gc-val-fila">' +
            '<label><small>Fecha de compra</small><input type="date" id="gcValFecha" value="' + gcEsc(c.fecha_compra || '') + '" onchange="gcExpGuardarValores()"></label>' +
            '<label class="ancho"><small>Proveedor</small><input type="text" id="gcValProveedor" value="' + gcEsc(c.proveedor || '') + '" maxlength="150" onchange="gcExpGuardarValores()"></label>' +
            '<label title="' + (c.oc_mano ? 'Escrito a mano. Bórralo para volver a sacarlo de los archivos.' : 'Sacado del nombre de los archivos o de la factura') + '"><small>N° OC' + (c.oc_mano ? ' (a mano)' : '') + '</small>' +
                '<input type="text" id="gcValOc" value="' + gcEsc(c.oc || '') + '" maxlength="100" placeholder="Ej: 124535" onchange="gcExpGuardarOc()"></label>' +
            '<label><small>Neto</small><input type="text" id="gcValNeto" inputmode="numeric" value="' + gcEsc(c.neto ? Math.round(c.neto).toLocaleString('es-CL') : '') + '" placeholder="Ej: 50.700" onchange="gcExpGuardarValores()"></label>' +
            '<div class="gc-val-dato"><small>IVA</small><b>' + (gcPesosCl(iva) || '—') + '</b></div>' +
            '<div class="gc-val-dato"><small>Total</small><b>' + (gcPesosCl(c.total) || '—') + '</b></div>' +
        '</div>' +
    '</div>';
}

/* Lo escrito queda como "a mano" y ya no lo pisa la factura. */
function gcExpGuardarValores() {
    const c = gcExpCarpeta(gcExpAbierta);
    if (!c) return;
    const d = new FormData();
    d.append('accion', 'carp_valores');
    d.append('id', String(c.id));
    d.append('fecha', document.getElementById('gcValFecha').value);
    d.append('neto', document.getElementById('gcValNeto').value);
    d.append('proveedor', document.getElementById('gcValProveedor').value);
    gcExpPedir(d).then(function (r) {
        Object.assign(c, r.valores || {});
        gcExpPintar();
        gcExpGuardado();
    }).catch(function (err) { alert(err.message); });
}

/* El N° de OC a mano; vacío vuelve a sacarlo de los archivos. */
function gcExpGuardarOc() {
    const c = gcExpCarpeta(gcExpAbierta);
    if (!c) return;
    const d = new FormData();
    d.append('accion', 'carp_oc');
    d.append('id', String(c.id));
    d.append('oc', document.getElementById('gcValOc').value);
    gcExpPedir(d).then(function (r) {
        Object.assign(c, r.valores || {});
        gcExpPintar();
        gcExpGuardado();
    }).catch(function (err) { alert(err.message); });
}

/* Borra lo escrito a mano y vuelve a sacar la fecha y el monto de la factura. */
function gcExpLeerFactura() {
    const c = gcExpCarpeta(gcExpAbierta);
    if (!c || !confirm('¿Borrar lo escrito a mano y volver a leer la fecha y el monto de la factura?')) return;
    const d = new FormData();
    d.append('accion', 'carp_valores');
    d.append('id', String(c.id));
    gcExpPedir(d).then(function (r) {
        Object.assign(c, r.valores || {});
        gcExpPintar();
    }).catch(function (err) { alert(err.message); });
}

/* =========================================================
   EL INFORME DEL MES
   Se elige el mes y se baja el Excel. Antes de bajarlo se ve cuántas compras
   son, el total, y qué carpetas no entran por no tener fecha.
   ========================================================= */
function gcInformeAbrir() {
    let v = document.getElementById('gcInforme');
    if (!v) {
        v = document.createElement('div');
        v.id = 'gcInforme';
        v.className = 'gc-inf-fondo';
        v.innerHTML =
            '<div class="gc-inf-ventana" role="dialog" aria-label="Informe del mes">' +
                '<div class="gc-inf-cab"><h3><i class="fas fa-file-excel"></i> Informe del mes</h3>' +
                    '<button type="button" class="gc-inf-cerrar" onclick="gcInformeCerrar()" title="Cerrar">&times;</button></div>' +
                '<div class="gc-inf-cuerpo">' +
                    '<label><small>Mes</small><select id="gcInfMes" onchange="gcInformeResumen()"></select></label>' +
                    '<div id="gcInfResumen"></div>' +
                '</div>' +
                '<div class="gc-inf-pie"><button type="button" class="btn gray sm" onclick="gcInformeCerrar()">Cancelar</button>' +
                    '<a class="btn yellow sm" id="gcInfBajar" href="#"><i class="fas fa-download"></i> Descargar Excel</a></div>' +
            '</div>';
        v.addEventListener('click', function (e) { if (e.target === v) gcInformeCerrar(); });
        document.body.appendChild(v);
    }
    /* Los meses con compras, del más nuevo al más viejo; y el mes en curso aunque
       todavía no tenga, que es el que se saca a fin de mes. */
    const meses = {};
    const hoy = new Date();
    meses[hoy.getFullYear() + '-' + String(hoy.getMonth() + 1).padStart(2, '0')] = true;
    GC_CARPETAS.forEach(function (c) { if (c.fecha_compra) meses[String(c.fecha_compra).substring(0, 7)] = true; });
    const lista = Object.keys(meses).sort().reverse();
    const sel = document.getElementById('gcInfMes');
    sel.innerHTML = lista.map(function (m) {
        const n = GC_CARPETAS.filter(function (c) { return String(c.fecha_compra || '').substring(0, 7) === m; }).length;
        const etiqueta = GC_MESES_NOMBRE[Number(m.substring(5, 7)) - 1] + ' ' + m.substring(0, 4);
        return '<option value="' + m + '">' + etiqueta.charAt(0).toUpperCase() + etiqueta.substring(1) + ' · ' + n + (n === 1 ? ' compra' : ' compras') + '</option>';
    }).join('');
    gcInformeResumen();
    v.classList.add('abierto');
}
function gcInformeCerrar() {
    const v = document.getElementById('gcInforme');
    if (v) v.classList.remove('abierto');
}
function gcInformeResumen() {
    const m = document.getElementById('gcInfMes').value;
    const delMes = GC_CARPETAS.filter(function (c) { return String(c.fecha_compra || '').substring(0, 7) === m; });
    const neto = delMes.reduce(function (s, c) { return s + (Number(c.neto) || 0); }, 0);
    const total = delMes.reduce(function (s, c) { return s + (Number(c.total) || 0); }, 0);
    const sinFecha = GC_CARPETAS.filter(function (c) { return !c.fecha_compra; });
    document.getElementById('gcInfResumen').innerHTML =
        '<div class="gc-inf-cifras"><div><small>Compras</small><b>' + delMes.length + '</b></div>' +
        '<div><small>Neto</small><b>' + (gcPesosCl(neto) || '$ 0') + '</b></div>' +
        '<div><small>Total con IVA</small><b>' + (gcPesosCl(total) || '$ 0') + '</b></div></div>' +
        (sinFecha.length
            ? '<p class="gc-inf-aviso"><i class="fas fa-circle-exclamation"></i> No entran porque no tienen fecha (no hay factura legible): <b>' +
              sinFecha.map(function (c) { return gcEsc(c.nombre); }).join(', ') + '</b>. Ábrelas y escribe la fecha y el monto.</p>'
            : '');
    document.getElementById('gcInfBajar').href = 'gestion_compras.php?informe_mes=' + encodeURIComponent(m);
}
document.addEventListener('keydown', function (e) { if (e.key === 'Escape') gcInformeCerrar(); });

function gcExpBorrarCarpeta() {
    const c = gcExpCarpeta(gcExpAbierta);
    if (!c) return;
    if (!confirm('¿Mandar la carpeta "' + c.nombre + '" y sus ' + c.archivos.length + ' archivo(s) a la papelera?\n\nSe puede recuperar desde la Papelera.')) return;
    const d = new FormData();
    d.append('accion', 'carp_borrar');
    d.append('id', String(c.id));
    gcExpPedir(d).then(function () {
        GC_CARPETAS = GC_CARPETAS.filter(function (x) { return Number(x.id) !== Number(c.id); });
        gcExpAbierta = null;
        gcExpPintar();
    }).catch(function (err) { alert(err.message); });
}

/* ---------- Hablar con el servidor ---------- */
function gcExpPedir(datos) {
    return fetch('gestion_compras.php', { method: 'POST', body: datos, credentials: 'same-origin' })
        .then(function (r) {
            return r.text().then(function (t) {
                let j = null;
                try { j = JSON.parse(t); } catch (e) { /* abajo */ }
                if (!j) throw new Error(r.status === 403 ? 'No tienes permisos para esto.' : 'El servidor no respondió bien.');
                if (!j.ok) throw new Error(j.error || 'No se pudo.');
                return j;
            });
        });
}

/* ---------- Subir: con el botón o arrastrando ---------- */
function gcExpElegirCarpetas() {
    if (gcExpSubiendo) return;
    if (gcVistaActual !== 'carpetas') gcVista('carpetas');
    document.getElementById('gcExpInputCarpetas').click();
}

function gcExpElegirArchivos() {
    if (gcExpSubiendo) return;
    document.getElementById('gcExpInputArchivos').click();
}

function gcExpDesdeInput(input, enCarpeta) {
    const lista = Array.from(input.files || []).map(function (f) {
        return { file: f, ruta: f.webkitRelativePath || f.name };
    });
    input.value = '';
    if (!lista.length) return;
    if (enCarpeta) gcExpSubir([{ id: gcExpAbierta, nombre: gcExpCarpeta(gcExpAbierta).nombre, files: lista.map(function (x) { return x.file; }) }]);
    else gcExpSubirLista(lista);
}

/* Cada subcarpeta de la elegida es una carpeta. Si se eligió una sola compra,
   esa es la carpeta. */
function gcExpSubirLista(lista) {
    lista = lista.filter(function (x) { return !GC_EXP_IGNORAR.test(x.file.name); });
    const partes = lista.map(function (x) { return x.ruta.split('/').filter(Boolean); });
    if (!lista.length) return;
    if (partes.every(function (p) { return p.length === 1; })) {
        gcExpAviso('mal', 'Eso son archivos sueltos. Para guardarlos, abre primero la carpeta donde van (o crea la carpeta en el computador y súbela entera).');
        return;
    }
    const raiz = partes[0][0];
    const contenedora = partes.every(function (p) { return p[0] === raiz; }) && partes.some(function (p) { return p.length >= 3; });

    const grupos = {};
    lista.forEach(function (x, i) {
        const p = partes[i];
        if (p.length === 1) return;   // suelto al lado de otras carpetas: no se sabe dónde va
        const nombre = contenedora ? (p.length >= 3 ? p[1] : raiz) : p[0];
        (grupos[nombre] = grupos[nombre] || []).push(x.file);
    });
    gcExpSubir(Object.keys(grupos).sort(function (a, b) { return a.localeCompare(b, 'es'); })
        .map(function (n) { return { id: null, nombre: n, files: grupos[n] }; }));
}

(function () {
    const zona = document.getElementById('gcExp');
    if (!zona || !GC_PUEDE_EDITAR) return;
    let dentro = 0;
    zona.addEventListener('dragenter', function (e) {
        if (!e.dataTransfer || Array.from(e.dataTransfer.types || []).indexOf('Files') === -1) return;
        e.preventDefault(); dentro++; zona.classList.add('encima');
    });
    zona.addEventListener('dragover', function (e) {
        if (!e.dataTransfer || Array.from(e.dataTransfer.types || []).indexOf('Files') === -1) return;
        e.preventDefault();
    });
    zona.addEventListener('dragleave', function () { if (--dentro <= 0) { dentro = 0; zona.classList.remove('encima'); } });
    zona.addEventListener('drop', function (e) {
        e.preventDefault();
        dentro = 0;
        zona.classList.remove('encima');
        if (gcExpSubiendo) return;
        /* Las entradas se toman ya: después del primer await el navegador las borra. */
        const entradas = Array.from(e.dataTransfer.items || [])
            .map(function (it) { return it.webkitGetAsEntry ? it.webkitGetAsEntry() : null; })
            .filter(Boolean);
        const lista = [];
        Promise.all(entradas.map(function (en) { return gcExpRecorrer(en, '', lista); })).then(function () {
            if (!lista.length) return;
            if (gcExpAbierta !== null) {
                /* Dentro de una carpeta abierta, todo lo que se suelta va a ella. */
                gcExpSubir([{ id: gcExpAbierta, nombre: gcExpCarpeta(gcExpAbierta).nombre,
                              files: lista.map(function (x) { return x.file; }).filter(function (f) { return !GC_EXP_IGNORAR.test(f.name); }) }]);
            } else {
                gcExpSubirLista(lista);
            }
        }).catch(function () { gcExpAviso('mal', 'No se pudo leer lo que soltaste. Prueba con el botón "Subir carpetas".'); });
    });
})();

/* Recorre una carpeta arrastrada; readEntries entrega de a lotes. */
function gcExpRecorrer(entrada, ruta, salida) {
    if (entrada.isFile) {
        return new Promise(function (ok, mal) { entrada.file(ok, mal); })
            .then(function (f) { salida.push({ file: f, ruta: ruta + f.name }); });
    }
    if (!entrada.isDirectory) return Promise.resolve();
    const lector = entrada.createReader();
    const base = ruta + entrada.name + '/';
    const leerLote = function () {
        return new Promise(function (ok, mal) { lector.readEntries(ok, mal); }).then(function (lote) {
            if (!lote.length) return;
            return lote.reduce(function (p, e) {
                return p.then(function () { return gcExpRecorrer(e, base, salida); });
            }, Promise.resolve()).then(leerLote);
        });
    };
    return leerLote();
}

function gcExpAviso(clase, html) {
    const caja = document.getElementById('gcExpAviso');
    caja.className = 'gc-exp-aviso ' + clase;
    caja.innerHTML = html + ' <button type="button" class="gc-exp-cerrar-aviso" onclick="this.parentNode.hidden=true" title="Cerrar">&times;</button>';
    caja.hidden = false;
}

function gcExpProgreso(hecho, total, texto) {
    const caja = document.getElementById('gcExpProgreso');
    caja.hidden = false;
    document.getElementById('gcExpBarra').style.width = (total ? Math.round(hecho * 100 / total) : 0) + '%';
    document.getElementById('gcExpProgresoTxt').textContent = texto;
}

/*
   Sube los grupos de a un archivo por vez. Antes de mandar cada uno se mira su
   huella: si la carpeta ya tiene ese mismo contenido, no se manda.
*/
function gcExpSubir(grupos) {
    grupos = grupos.filter(function (g) { return g.files.length; });
    if (!grupos.length || gcExpSubiendo) return;
    gcExpSubiendo = true;
    document.getElementById('gcExpAviso').hidden = true;

    const total = grupos.reduce(function (s, g) { return s + g.files.length; }, 0);
    let hecho = 0, nuevos = 0, yaEstaban = 0, carpetasNuevas = 0;
    const errores = [];

    gcExpProgreso(0, total, 'Preparando ' + total + ' archivos…');

    grupos.reduce(function (cadena, g) {
        return cadena.then(function () {
            /* La carpeta: la que se abrió, la que tiene ese nombre, o una nueva. */
            const existente = g.id ? gcExpCarpeta(g.id)
                : GC_CARPETAS.find(function (c) { return c.nombre.trim().toLowerCase() === g.nombre.trim().toLowerCase(); });
            const huellas = {};
            (existente ? existente.archivos : []).forEach(function (a) { if (a.sha1) huellas[a.sha1] = true; });

            const abrir = existente ? Promise.resolve(existente.id) : (function () {
                const d = new FormData();
                d.append('accion', 'carp_abrir');
                d.append('nombre', g.nombre);
                return gcExpPedir(d).then(function (r) { if (r.nueva) carpetasNuevas++; return r.id; });
            })();

            return abrir.then(function (idCarpeta) {
                return g.files.reduce(function (p, f) {
                    return p.then(function () {
                        gcExpProgreso(hecho, total, 'Subiendo ' + (hecho + 1) + ' de ' + total + ' · ' + g.nombre + ' / ' + f.name);
                        return gcExpHuella(f).then(function (h) {
                            if (h && huellas[h]) { yaEstaban++; return; }
                            const d = new FormData();
                            d.append('accion', 'carp_subir');
                            d.append('id', String(idCarpeta));
                            d.append('archivo', f, f.name);
                            return gcExpPedir(d).then(function (r) {
                                if (r.estado === 'ya_estaba') yaEstaban++; else nuevos++;
                                if (h) huellas[h] = true;
                            });
                        }).catch(function (err) {
                            errores.push(g.nombre + ' / ' + f.name + ': ' + err.message);
                        }).then(function () { hecho++; });
                    });
                }, Promise.resolve());
            }).catch(function (err) {
                errores.push(g.nombre + ': ' + err.message);
                hecho += g.files.length;
            });
        });
    }, Promise.resolve()).then(function () {
        gcExpProgreso(total, total, 'Actualizando…');
        const d = new FormData();
        d.append('accion', 'carp_listar');
        return gcExpPedir(d).then(function (r) { GC_CARPETAS = r.carpetas || []; }).catch(function () { /* se ve al recargar */ });
    }).then(function () {
        gcExpSubiendo = false;
        document.getElementById('gcExpProgreso').hidden = true;
        gcExpPintar();
        let txt = '<i class="fas fa-check"></i> Listo: ' + grupos.length + (grupos.length === 1 ? ' carpeta' : ' carpetas') +
                  (carpetasNuevas ? ' (' + carpetasNuevas + (carpetasNuevas === 1 ? ' nueva' : ' nuevas') + ')' : '') +
                  ' · ' + nuevos + (nuevos === 1 ? ' archivo guardado' : ' archivos guardados') +
                  (yaEstaban ? ' · ' + yaEstaban + ' ya estaban' : '') + '.';
        if (errores.length) {
            gcExpAviso('mal', txt + '<br><b>' + errores.length + ' no se pudieron subir:</b><br>' + errores.map(gcEsc).join('<br>'));
        } else {
            gcExpAviso('bien', txt);
        }
    });
}

/* La huella sha1 de un archivo. El navegador la calcula solo en una página
   segura (https o localhost); entrando por la IP del servidor no la ofrece y se
   calcula a mano. */
function gcExpHuella(file) {
    return file.arrayBuffer().then(function (buf) {
        if (window.crypto && crypto.subtle && crypto.subtle.digest) {
            return crypto.subtle.digest('SHA-1', buf).then(function (h) {
                return Array.from(new Uint8Array(h)).map(function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
            });
        }
        return gcSha1(buf);
    }).catch(function () { return ''; });
}

function gcSha1(buffer) {
    const bytes = new Uint8Array(buffer);
    const len = bytes.length;
    const nPalabras = (((len + 8) >> 6) + 1) * 16;
    const w = new Int32Array(nPalabras);
    for (let i = 0; i < len; i++) w[i >> 2] |= bytes[i] << (24 - (i % 4) * 8);
    w[len >> 2] |= 0x80 << (24 - (len % 4) * 8);
    w[nPalabras - 2] = Math.floor(len / 0x20000000);
    w[nPalabras - 1] = (len * 8) >>> 0;
    let h0 = 0x67452301, h1 = 0xEFCDAB89, h2 = 0x98BADCFE, h3 = 0x10325476, h4 = 0xC3D2E1F0;
    const W = new Int32Array(80);
    for (let off = 0; off < nPalabras; off += 16) {
        for (let t = 0; t < 16; t++) W[t] = w[off + t];
        for (let t = 16; t < 80; t++) { const x = W[t - 3] ^ W[t - 8] ^ W[t - 14] ^ W[t - 16]; W[t] = (x << 1) | (x >>> 31); }
        let a = h0, b = h1, c = h2, d = h3, e = h4;
        for (let t = 0; t < 80; t++) {
            let f, k;
            if (t < 20) { f = (b & c) | (~b & d); k = 0x5A827999; }
            else if (t < 40) { f = b ^ c ^ d; k = 0x6ED9EBA1; }
            else if (t < 60) { f = (b & c) | (b & d) | (c & d); k = 0x8F1BBCDC; }
            else { f = b ^ c ^ d; k = 0xCA62C1D6; }
            const tmp = (((a << 5) | (a >>> 27)) + f + e + k + W[t]) | 0;
            e = d; d = c; c = (b << 30) | (b >>> 2); b = a; a = tmp;
        }
        h0 = (h0 + a) | 0; h1 = (h1 + b) | 0; h2 = (h2 + c) | 0; h3 = (h3 + d) | 0; h4 = (h4 + e) | 0;
    }
    return [h0, h1, h2, h3, h4].map(function (h) { return ('00000000' + (h >>> 0).toString(16)).slice(-8); }).join('');
}

/* Al cargar: la vista que se usó la última vez (la primera vez, carpetas). */
document.addEventListener('DOMContentLoaded', function () {
    const sec = document.getElementById('gcPrincipal');
    /* Desde la ficha de una persona en Usuarios se llega con ?carpeta=ID: se
       abre directo esa carpeta. */
    const pedida = Number(new URLSearchParams(location.search).get('carpeta') || 0);
    if (pedida && gcExpCarpeta(pedida)) {
        gcExpAbierta = pedida;
        gcVista('carpetas');
        return;
    }
    gcVista(sec ? sec.dataset.vista : 'carpetas');
});

function gcTipoPapel(boton) {
    gcTipoPapelActivo = boton.dataset.tipo || '';
    document.querySelectorAll('#gcPapelesTipos button').forEach(function (b) {
        b.classList.toggle('activo', b === boton);
    });
    gcFiltrarPapeles();
}

/* Sin tildes y en minúscula, para que "cotizacion" encuentre "cotización". */
function gcSinTildes(txt) {
    return String(txt || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
}

function gcFiltrarPapeles() {
    const busca = gcSinTildes(document.getElementById('gcPapelesBusca').value);
    const cuerpo = document.getElementById('gcPapelesCuerpo');
    const vacio = document.getElementById('gcPapelesVacio');
    if (!cuerpo) return;

    const encontrados = GC_PAPELES.filter(function (p) {
        /* "La que se compró" es un subconjunto de las cotizaciones, no otro tipo. */
        if (gcTipoPapelActivo === 'cot' && p.clase !== 'cot' && p.clase !== 'elegida') return false;
        if (gcTipoPapelActivo !== '' && gcTipoPapelActivo !== 'cot' && p.clase !== gcTipoPapelActivo) return false;
        if (busca === '') return true;
        const heno = gcSinTildes([p.tipo, p.proveedor, p.producto, p.usuario, p.cot_numero, p.fecha, p.nombre].join(' '));
        return heno.indexOf(busca) !== -1;
    });

    cuerpo.innerHTML = encontrados.map(function (p) {
        const abrible = String(p.link || '') !== '';
        return '<tr class="' + (abrible ? 'abrible' : '') + '"' +
                   (abrible ? ' onclick="window.open(\'' + p.link + '\', \'_blank\')"' : '') + '>' +
            '<td><span class="gc-tipo-papel ' + p.clase + '">' + gcEsc(p.tipo) + '</span></td>' +
            '<td><b>' + gcEsc(p.proveedor || '—') + '</b>' +
                (p.cot_numero ? '<br><span class="gc-nota">N° ' + gcEsc(p.cot_numero) + '</span>' : '') + '</td>' +
            '<td>' + gcEsc(p.producto || '—') + '</td>' +
            '<td>' + gcEsc(gcFechaCorta(p.fecha)) + '</td>' +
            '<td>' + gcEsc(p.usuario || '—') + '</td>' +
            '<td class="der">' + (abrible
                ? '<span class="gc-papel-abrir"><i class="fas fa-file-pdf"></i> Abrir</span>'
                : '<span class="gc-papel-sin">sin archivo</span>') + '</td>' +
            '</tr>';
    }).join('');

    if (vacio) vacio.hidden = encontrados.length > 0;

    const cuenta = document.getElementById('gcPapelesCuenta');
    if (cuenta) {
        const total = GC_PAPELES.length;
        cuenta.textContent = encontrados.length === total
            ? total + (total === 1 ? ' papel guardado' : ' papeles guardados')
            : encontrados.length + ' de ' + total;
    }
}

/* 2026-09-04 se lee mejor como 04-09-2026. */
function gcFechaCorta(f) {
    const m = String(f || '').match(/^(\d{4})-(\d{2})-(\d{2})/);
    return m ? (m[3] + '-' + m[2] + '-' + m[1]) : (f || '');
}

document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    const caja = document.getElementById('gcPapeles');
    if (caja && caja.classList.contains('abierto')) gcCerrarPapeles();
});
let gcgProds = 0;

function gcAbrirGuiado() {
    const caja = document.getElementById('gcGuiado');
    if (!caja) return;

    /* Todo en blanco: la ventana se reusa. */
    document.getElementById('gcGuiadoCot').value = '';
    document.getElementById('gcGuiadoOc').value = '';
    document.getElementById('gcgProveedor').value = '';
    document.getElementById('gcgNumero').value = '';
    document.getElementById('gcgFecha').value = new Date().toISOString().slice(0, 10);
    document.getElementById('gcgMotivo').value = '';
    document.getElementById('gcgBodega').checked = true;
    document.getElementById('gcgProductos').innerHTML = '';
    document.getElementById('gcSoltarCot').className = 'gc-soltar-cot';
    document.getElementById('gcSoltarCotTexto').textContent = 'Elegir el PDF de la cotización';
    document.getElementById('gcSoltarOc').className = 'gc-soltar-chico';
    document.getElementById('gcSoltarOcTexto').textContent = 'Elegir el PDF';
    const aviso = document.getElementById('gcGuiadoAvisoCot');
    aviso.hidden = true;
    aviso.className = 'gc-aviso-cot';

    gcgProds = 0;
    gcgAgregarProducto();

    caja.classList.add('abierto');
    caja.setAttribute('aria-hidden', 'false');
}

function gcCerrarGuiado() {
    const caja = document.getElementById('gcGuiado');
    if (!caja) return;
    caja.classList.remove('abierto');
    caja.setAttribute('aria-hidden', 'true');
}

/* Un bloque por producto: es lo que se convierte en una fila de la grilla. */
function gcgAgregarProducto(datos) {
    const cont = document.getElementById('gcgProductos');
    if (!cont) return null;
    const d = datos || {};
    const i = gcgProds++;

    const caja = document.createElement('div');
    caja.className = 'gc-producto';
    caja.dataset.prod = String(i);
    caja.innerHTML =
        '<button type="button" class="gc-producto-quitar" onclick="gcgQuitarProducto(this)" title="Sacar este producto">&times;</button>' +
        '<div class="gc-ancho">' +
            '<label>Qué es</label>' +
            '<input type="text" class="form-control gcg-producto" maxlength="255" placeholder="Notebook Lenovo V14 16GB 512GB" value="' + gcEsc(d.descripcion || '') + '">' +
        '</div>' +
        '<div>' +
            '<label>Categoría</label>' +
            '<input type="text" class="form-control gcg-categoria" list="gcCategorias" maxlength="60" placeholder="Notebook" value="' + gcEsc(d.categoria || '') + '">' +
        '</div>' +
        '<div>' +
            '<label>Cantidad</label>' +
            '<input type="text" class="form-control gcg-cantidad" inputmode="numeric" value="' + gcEsc(String(d.cantidad || 1)) + '">' +
        '</div>' +
        '<div>' +
            '<label>Precio neto total</label>' +
            '<input type="text" class="form-control gcg-precio" inputmode="numeric" placeholder="759.900" oninput="gcFormatearMiles(this)" value="' + gcEsc(d.precio || '') + '">' +
        '</div>' +
        '<div class="gc-ancho">' +
            '<label>Para quién es</label>' +
            '<input type="text" class="form-control gcg-usuario" maxlength="180" placeholder="Nombre de la persona, o el área" value="' + gcEsc(d.usuario || '') + '">' +
        '</div>';

    cont.appendChild(caja);
    gcgPintarResumen();
    return caja;
}

function gcgQuitarProducto(boton) {
    const caja = boton.closest('.gc-producto');
    if (!caja) return;
    if (document.querySelectorAll('#gcgProductos .gc-producto').length <= 1) {
        /* Siempre queda uno: sin producto no hay compra que registrar. */
        caja.querySelectorAll('input').forEach(function (i) { i.value = ''; });
        return;
    }
    caja.remove();
    gcgPintarResumen();
}

/* Abajo se dice cuantas compras van a quedar y por cuanto: es la unica cuenta
   que hay que revisar antes de apretar. */
function gcgPintarResumen() {
    const cajas = document.querySelectorAll('#gcgProductos .gc-producto');
    let cuantas = 0;
    let total = 0;
    cajas.forEach(function (c) {
        const prod = (c.querySelector('.gcg-producto') || {}).value || '';
        if (String(prod).trim() === '') return;
        cuantas++;
        total += gcNumeroDeTexto((c.querySelector('.gcg-precio') || {}).value || '');
    });
    const el = document.getElementById('gcgResumen');
    if (!el) return;
    if (cuantas === 0) {
        el.textContent = 'Escribe al menos un producto.';
        return;
    }
    el.textContent = cuantas + (cuantas === 1 ? ' compra' : ' compras')
        + (total > 0 ? ' · $' + gcMiles(String(Math.round(total))) + ' neto' : '');
}

/* "759.900" o "$759.900" pasa a 759900. */
function gcNumeroDeTexto(txt) {
    const limpio = String(txt || '').replace(/[^0-9]/g, '');
    return limpio === '' ? 0 : parseInt(limpio, 10);
}

/* El PDF de la cotizacion: lo lee el mismo analizador de siempre. */
function gcGuiadoLeerCot(input) {
    const archivo = input.files && input.files[0];
    const marca = document.getElementById('gcSoltarCot');
    const texto = document.getElementById('gcSoltarCotTexto');
    const aviso = document.getElementById('gcGuiadoAvisoCot');

    if (!archivo) return;
    if (!/\.pdf$/i.test(archivo.name)) {
        input.value = '';
        gcgAviso('De una imagen no se puede sacar el texto. Escribe los datos a mano.', true);
        return;
    }

    marca.className = 'gc-soltar-cot leyendo';
    texto.textContent = 'Leyendo ' + archivo.name + '…';
    aviso.hidden = true;

    const cuerpo = new FormData();
    cuerpo.append('archivo', archivo);

    fetch('analizar_cotizacion.php', { method: 'POST', body: cuerpo, cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (res) {
            if (!res || !res.ok) {
                marca.className = 'gc-soltar-cot listo';
                texto.textContent = archivo.name;
                gcgAviso((res && res.error) ? res.error : 'No se pudo leer el PDF. Escribe los datos a mano — el archivo igual queda guardado.', true);
                return;
            }
            gcgVolcar(res, archivo.name);
            marca.className = 'gc-soltar-cot listo';
            texto.textContent = archivo.name;
        })
        .catch(function () {
            marca.className = 'gc-soltar-cot listo';
            texto.textContent = archivo.name;
            gcgAviso('No se pudo leer el PDF. Escribe los datos a mano — el archivo igual queda guardado.', true);
        });
}

function gcgAviso(txt, malo) {
    const aviso = document.getElementById('gcGuiadoAvisoCot');
    if (!aviso) return;
    aviso.textContent = txt;
    aviso.className = 'gc-aviso-cot' + (malo ? ' malo' : '');
    aviso.hidden = false;
}

/* Lo que se leyo del PDF pasa a los campos. Se reusa lo que ya existia para
   sacar el proveedor y para adivinar la categoria. */
function gcgVolcar(res, nombreArchivo) {
    const d = res.datos || {};
    const items = Array.isArray(d.items) ? d.items : [];
    const puestos = [];
    const faltaron = [];

    const quien = gcProveedorDeLaCotizacion(d, nombreArchivo);
    if (quien.nombre) {
        document.getElementById('gcgProveedor').value = quien.nombre;
        puestos.push('proveedor');
    } else {
        faltaron.push('el proveedor');
    }
    if (d.folio) {
        document.getElementById('gcgNumero').value = d.folio;
        puestos.push('N° de cotización');
    } else {
        faltaron.push('el N° de cotización');
    }
    if (d.fecha) {
        document.getElementById('gcgFecha').value = d.fecha;
        puestos.push('fecha');
    } else {
        faltaron.push('la fecha');
    }

    if (items.length) {
        document.getElementById('gcgProductos').innerHTML = '';
        gcgProds = 0;
        items.forEach(function (item) {
            const leido = parseInt(item.precio, 10);
            gcgAgregarProducto({
                descripcion: item.descripcion || '',
                categoria: gcCategoriaDeProducto(item.descripcion || ''),
                cantidad: Math.max(1, parseInt(item.cantidad, 10) || 1),
                precio: (!isNaN(leido) && leido > 0) ? gcMiles(String(leido)) : ''
            });
        });
        puestos.push(items.length === 1 ? '1 producto' : items.length + ' productos');
    } else {
        faltaron.push('los productos');
    }

    let txt = puestos.length ? 'Se llenó: ' + puestos.join(', ') + '.' : '';
    if (faltaron.length) txt += (txt ? ' ' : '') + 'Falta escribir a mano: ' + faltaron.join(', ') + '.';
    gcgAviso(txt || 'El PDF quedó cargado, pero no se pudo sacar ningún dato.', faltaron.length > 0);
    gcgPintarResumen();
}

function gcGuiadoMarcarOc(input) {
    const archivo = input.files && input.files[0];
    const marca = document.getElementById('gcSoltarOc');
    const texto = document.getElementById('gcSoltarOcTexto');
    if (!archivo) {
        marca.className = 'gc-soltar-chico';
        texto.textContent = 'Elegir el PDF';
        return;
    }
    marca.className = 'gc-soltar-chico listo';
    texto.textContent = archivo.name;
}

/*
   REGISTRAR

   Se crea una fila de la grilla por producto, se le escriben los datos y se
   manda el formulario de siempre. Los PDF se pasan con DataTransfer al campo de
   archivo de la fila, que es como ya viajaban.
*/
function gcgRegistrar() {
    const proveedor = document.getElementById('gcgProveedor').value.trim();
    const numero = document.getElementById('gcgNumero').value.trim();
    const fecha = document.getElementById('gcgFecha').value;
    const motivo = document.getElementById('gcgMotivo').value.trim();
    const aBodega = document.getElementById('gcgBodega').checked;

    const cajas = Array.prototype.slice.call(document.querySelectorAll('#gcgProductos .gc-producto'));
    const conProducto = cajas.filter(function (c) {
        return String((c.querySelector('.gcg-producto') || {}).value || '').trim() !== '';
    });

    if (!conProducto.length) {
        gcgAviso('Falta escribir qué se compró.', true);
        document.querySelector('#gcgProductos .gcg-producto')?.focus();
        return;
    }
    if (!fecha) {
        gcgAviso('Falta la fecha de la compra.', true);
        document.getElementById('gcgFecha').focus();
        return;
    }

    const cotInput = document.getElementById('gcGuiadoCot');
    const ocInput = document.getElementById('gcGuiadoOc');
    const cotArchivo = cotInput.files && cotInput.files[0];
    const ocArchivo = ocInput.files && ocInput.files[0];

    const vacio = document.querySelector('.gc-vacio');
    if (vacio) vacio.style.display = 'none';

    /* El PDF se manda UNA vez y el servidor lo cuelga a todas las compras de la
       misma cotizacion, igual que ya hacia con la de la grilla. */
    let primera = true;

    conProducto.forEach(function (caja) {
        const fila = gcNuevaFilaDesdeMolde(null);
        if (!fila) return;

        const poner = function (prefijo, valor) {
            const campo = fila.querySelector('[name^="' + prefijo + '"]');
            if (campo) campo.value = valor;
        };

        poner('fila_fecha', fecha);
        poner('fila_numero', numero);
        poner('fila_proveedor', proveedor);
        poner('fila_categoria', (caja.querySelector('.gcg-categoria') || {}).value || '');
        poner('fila_producto', (caja.querySelector('.gcg-producto') || {}).value || '');
        poner('fila_cantidad', (caja.querySelector('.gcg-cantidad') || {}).value || '1');
        poner('fila_precio', (caja.querySelector('.gcg-precio') || {}).value || '');
        poner('fila_usuario', (caja.querySelector('.gcg-usuario') || {}).value || '');

        /* El motivo viaja escondido con la fila: el campo no existe en el molde
           porque en la grilla no se pide, así que se agrega acá. */
        if (motivo !== '') {
            const idx = gcIndiceDeFila(fila);
            const oculto = document.createElement('input');
            oculto.type = 'hidden';
            oculto.name = 'fila_motivo[' + idx + ']';
            oculto.value = motivo;
            fila.querySelector('td').appendChild(oculto);
        }

        if (primera) {
            if (cotArchivo) gcgPasarArchivo(fila, 'fila_cotizacion', cotArchivo);
            if (ocArchivo) gcgPonerOc(fila, ocArchivo);
            primera = false;
        }
    });

    gcCerrarGuiado();

    /* Y se guarda con la misma función del botón de siempre. La casilla del paso
       5 reemplaza al diálogo de "dónde guardar" que salía después de apretar. */
    gcGuardarCon(aBodega ? 'ambos' : 'solo_compras');
}

/* El índice que el molde le puso a los name de esta fila. */
function gcIndiceDeFila(fila) {
    const campo = fila.querySelector('[name^="fila_id"]');
    if (!campo) return 0;
    const m = String(campo.name).match(/\[(\d+)\]/);
    return m ? m[1] : 0;
}

/* Mete un File en el input de archivo de la fila. */
function gcgPasarArchivo(fila, prefijo, archivo) {
    const campo = fila.querySelector('input[type=file][name^="' + prefijo + '"]');
    if (!campo || typeof DataTransfer === 'undefined') return false;
    try {
        const dt = new DataTransfer();
        dt.items.add(archivo);
        campo.files = dt.files;
        const marca = campo.closest('.gc-leer-cot');
        if (marca) gcMarcarCotizacionLista(marca, archivo.name);
        return true;
    } catch (e) {
        return false;
    }
}

/* La OC no está en el molde: se le agrega su campo a la fila. */
function gcgPonerOc(fila, archivo) {
    if (typeof DataTransfer === 'undefined') return false;
    const idx = gcIndiceDeFila(fila);
    const campo = document.createElement('input');
    campo.type = 'file';
    campo.name = 'fila_oc[' + idx + ']';
    campo.style.display = 'none';
    fila.querySelector('td').appendChild(campo);
    try {
        const dt = new DataTransfer();
        dt.items.add(archivo);
        campo.files = dt.files;
        return true;
    } catch (e) {
        campo.remove();
        return false;
    }
}

/* El resumen del pie se actualiza mientras se escribe. */
document.addEventListener('input', function (e) {
    if (!e.target.closest || !e.target.closest('#gcgProductos')) return;
    gcgPintarResumen();
});

/* Esc cierra la ventana. */
document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    const caja = document.getElementById('gcGuiado');
    if (caja && caja.classList.contains('abierto')) gcCerrarGuiado();
});
function gcAgregarFila() {
    const fila = gcNuevaFilaDesdeMolde(null);
    if (!fila) return;

    const vacio = document.querySelector('.gc-vacio');
    if (vacio) vacio.style.display = 'none';

    const primero = fila.querySelector('input[name^="fila_producto"]');
    if (primero) primero.focus();
    gcMarcarCambios();
}

/* El lápiz cambia las celdas de una fila guardada por campos, con lo que ya
   tenía. Los datos salen del propio <tr>, sin pedirlos de nuevo. */
function gcEditarFila(boton) {
    const fila = boton.closest('tr');
    if (!fila || fila.classList.contains('gc-editando')) return;

    let d = {};
    try { d = JSON.parse(fila.dataset.fila || '{}'); } catch (e) { d = {}; }
    const i = gcIdx++;
    const anexoFilas = (GC_ANEXOS[d.id] || []);
    const tieneElegida = anexoFilas.some(function (f) { return Number(f.elegida) === 1; });

    fila.classList.add('gc-editando');
    fila.dataset.nueva = '0';
    fila.innerHTML =
        '<td class="col-num">' +
            '<input type="hidden" name="fila_id[' + i + ']" value="' + Number(d.id || 0) + '">' +
            '<i class="fas fa-pen" style="font-size:9px"></i></td>' +
        '<td class="cen gc-col-cot"><label class="gc-leer-cot" title="Elige el PDF de la cotización y esta fila se llena sola">' +
            '<input type="file" name="fila_cotizacion[' + i + ']" accept="application/pdf,.pdf" onchange="gcLeerCotizacion(this)">' +
            '<i class="fas fa-file-arrow-up"></i> <span>Subir</span></label></td>' +
        '<td><input type="date" class="form-control gc-fecha-in" name="fila_fecha[' + i + ']" value="' + gcEsc(d.fecha) + '" required></td>' +
        '<td><input type="text" class="form-control" name="fila_numero[' + i + ']" value="' + gcEsc(d.numero) + '" maxlength="60"></td>' +
        '<td><input type="text" class="form-control" name="fila_proveedor[' + i + ']" value="' + gcEsc(d.proveedor) + '" maxlength="180"></td>' +
        '<td><input type="text" class="form-control gc-categoria" name="fila_categoria[' + i + ']" value="' + gcEsc(d.categoria) + '" list="gcCategorias" maxlength="60"></td>' +
        '<td><input type="text" class="form-control" name="fila_producto[' + i + ']" value="' + gcEsc(d.producto) + '" maxlength="255" required></td>' +
        '<td class="der"><input type="text" class="form-control gc-cant" name="fila_cantidad[' + i + ']" value="' + Number(d.cantidad || 1) + '" inputmode="numeric"></td>' +
        '<td class="der"><input type="text" class="form-control gc-precio" name="fila_precio[' + i + ']" value="' + gcEsc(gcMiles(d.precio)) + '" inputmode="numeric" oninput="gcFormatearMiles(this)"></td>' +
        '<td>' + gcCajaPersonas('fila_usuario[' + i + ']', d.usuario) + '</td>' +
        /* En una fila que se está editando el anexo también guarda primero, así
           lo escrito no se pierde al ir al anexo. */
        '<td class="cen"><button type="button" class="gc-anexo-btn' + (anexoFilas.length ? ' tiene' : '') + '" ' +
            'onclick="gcAnexoDeFilaEnEdicion(this)" title="Guarda esta fila y abre su anexo">' +
            '<i class="fas fa-scale-balanced"></i> ' + anexoFilas.length + (tieneElegida ? ' <i class="fas fa-check" style="color:#147a35"></i>' : '') + '</button></td>' +
        '<td><div class="gc-acciones">' +
            '<button type="button" class="btn gray sm" onclick="location.reload()" title="Descartar los cambios de esta fila">' +
                '<i class="fas fa-rotate-left"></i></button>' +
        '</div></td>';

    /* La caja de personas recién dibujada: su contador al día. */
    fila.querySelectorAll('.gc-chips').forEach(gcSincronizarPersonas);

    const foco = fila.querySelector('input[name^="fila_producto"]');
    if (foco) foco.focus();
    gcMarcarCambios();
}

function gcQuitarFilaNueva(boton) {
    const fila = boton.closest('tr');
    if (fila) fila.remove();
    gcMarcarCambios();
}

/* ------------------------------------ a quién va: una etiqueta por persona */

/*
   EL USUARIO FINAL, CUANDO VAN VARIOS
   Una cotización puede ser de 4 computadores para 4 personas distintas. Antes eso
   se escribía en una casilla separando con coma, y esa coma era una regla
   invisible: quien no la sabía nunca la iba a descubrir.

   Ahora cada persona queda como una etiqueta con su ✕. Se busca, se aprieta y se
   pega; para sacarla, se aprieta la ✕. No hay nada que memorizar y de una mirada
   se ve cuántos van.

   Lo que se guarda sigue siendo el mismo texto con comas, en un campo escondido:
   así ni la base ni el resto del sistema cambian.
*/

/* Los nombres que hay en una caja, leídos de sus etiquetas. */
function gcPersonasDe(caja) {
    return Array.from(caja.querySelectorAll('.gc-chip')).map(function (chip) {
        return chip.getAttribute('data-nombre') || '';
    }).filter(function (n) { return n !== ''; });
}

/* Deja el campo escondido al día y actualiza el contador "2 de 4". */
function gcSincronizarPersonas(caja) {
    const oculto = caja.querySelector('input[type=hidden]');
    const personas = gcPersonasDe(caja);
    if (oculto) oculto.value = personas.join(', ');

    /*
       El contador solo dice cuántos van, y nada más. Antes lo comparaba con la
       cantidad de la compra ("1 de 4") y eso se leía como una obligación de poner
       cuatro nombres, cuando no lo es: los cuatro equipos pueden ser todos para
       casa matriz, o para una sola persona, o repartidos como sea.
    */
    const cuenta = caja.querySelector('.gc-chips-cuenta');
    if (cuenta) {
        cuenta.textContent = personas.length > 1 ? personas.length : '';
        cuenta.classList.remove('ojo');
    }
}

/*
   Agrega un nombre como etiqueta. Si ya estaba, no se repite.

   Si lo escrito es una persona del maestro —aunque venga en minúsculas o con otra
   tilde— queda con el nombre tal como está escrito allá. Así "benjamin henriquez"
   se guarda como "Benjamin Henriquez" y después se puede cruzar. Lo que no es una
   persona ("Casa Matriz", un área) queda exactamente como se escribió.
*/
function gcAgregarPersona(caja, nombre) {
    let limpio = String(nombre || '').trim().replace(/^,+|,+$/g, '').trim();
    if (limpio === '') return;

    /* Ojo: GC_GENTE se declara con const, así que no está en window. */
    if (typeof GC_GENTE !== 'undefined' && GC_GENTE && GC_GENTE.length) {
        const buscada = gcNormalizar(limpio);
        for (const persona of GC_GENTE) {
            if (gcNormalizar(persona.nombre) === buscada) { limpio = persona.nombre; break; }
        }
    }

    const yaEstan = gcPersonasDe(caja).map(function (n) { return gcNormalizar(n); });
    if (yaEstan.indexOf(gcNormalizar(limpio)) !== -1) return;

    const chip = document.createElement('span');
    chip.className = 'gc-chip';
    chip.setAttribute('data-nombre', limpio);
    chip.innerHTML = '<b></b><button type="button" title="Sacar a esta persona de la compra"' +
                     ' onclick="gcQuitarPersona(this)">&times;</button>';
    chip.querySelector('b').textContent = limpio;

    const busca = caja.querySelector('.gc-chips-busca');
    caja.insertBefore(chip, busca);
    gcSincronizarPersonas(caja);
    gcMarcarCambios();
}

function gcQuitarPersona(boton) {
    const chip = boton.closest('.gc-chip');
    const caja = boton.closest('.gc-chips');
    if (!chip || !caja) return;
    chip.remove();
    gcSincronizarPersonas(caja);
    gcMarcarCambios();
    const busca = caja.querySelector('.gc-chips-busca');
    if (busca) busca.focus();
}

/*
   El texto escrito pasa a ser etiqueta con Enter, con coma o al salir del campo.
   La coma se sigue aceptando para quien ya la tenía en el dedo, pero ya no hace
   falta saberla.
*/
function gcPasarAEtiqueta(campo) {
    const caja = campo.closest('.gc-chips');
    if (!caja) return;
    const texto = campo.value.trim();
    if (texto === '') return;
    texto.split(',').forEach(function (t) { gcAgregarPersona(caja, t); });
    campo.value = '';
    gcCerrarBuscaGente();
}

/* Teclas dentro de la casilla de personas. */
function gcTeclaEnPersonas(campo, e) {
    const caja = campo.closest('.gc-chips');
    if (!caja) return;

    /*
       Con la lista abierta, las flechas y el Escape son de la lista.

       El Enter, en cambio, es SIEMPRE lo que se escribió, salvo que se haya bajado
       con las flechas hasta una persona. Antes se le pasaba el Enter a la lista sin
       más, y si lo escrito no calzaba con nadie —"casa matriz", que no es una
       persona— la lista no tenía a quién elegir y el Enter se perdía: no quedaba la
       etiqueta ni pasaba nada.
    */
    const listaAbierta = document.getElementById('gcBuscaGente');
    const usandoLista = listaAbierta && listaAbierta.classList.contains('abierto') && gcCampoGente === campo;

    if (usandoLista && (e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === 'Escape')) {
        gcTeclaEnGente(campo, e);
        return;
    }
    /* Enter con una persona marcada con las flechas: se elige esa. */
    if (usandoLista && e.key === 'Enter' && gcMarcado >= 0) {
        gcTeclaEnGente(campo, e);
        return;
    }

    if (e.key === 'Enter' || e.key === ',') {
        e.preventDefault();
        gcPasarAEtiqueta(campo);
        return;
    }
    /* Borrar con la casilla vacía saca la última etiqueta. */
    if (e.key === 'Backspace' && campo.value === '') {
        const chips = caja.querySelectorAll('.gc-chip');
        if (chips.length) {
            chips[chips.length - 1].remove();
            gcSincronizarPersonas(caja);
            gcMarcarCambios();
        }
    }
}

/* Al hacer clic en cualquier parte de la caja, el foco va a la casilla. */
function gcFocoEnPersonas(caja, e) {
    if (e.target.closest('.gc-chip')) return;
    const busca = caja.querySelector('.gc-chips-busca');
    if (busca) busca.focus();
}

/*
   Arma la caja de personas con lo que venía guardado. Los valores viejos pueden
   traer los nombres separados con coma, con " y " o con " / ": las tres se
   entienden, así "Hector Oliva y Luis Burgos" entra como dos etiquetas.
*/
function gcSepararNombres(valor) {
    return String(valor || '')
        .split(/\s*(?:,|\/|\s+y\s+|\s+e\s+)\s*/i)
        .map(function (t) { return t.trim(); })
        .filter(function (t) { return t !== ''; });
}

function gcCajaPersonas(nombreCampo, valor) {
    return '<div class="gc-chips" onclick="gcFocoEnPersonas(this, event)">' +
           gcSepararNombres(valor).map(function (n) {
               return '<span class="gc-chip" data-nombre="' + gcEsc(n) + '"><b>' + gcEsc(n) + '</b>' +
                      '<button type="button" title="Sacar a esta persona de la compra"' +
                      ' onclick="gcQuitarPersona(this)">&times;</button></span>';
           }).join('') +
           '<input type="text" class="gc-chips-busca" autocomplete="off"' +
           ' placeholder="Buscar a quién va..."' +
           ' oninput="gcBuscarGente(this)" onkeydown="gcTeclaEnPersonas(this, event)"' +
           ' onblur="gcSalirDePersonas(this)">' +
           '<span class="gc-chips-cuenta"></span>' +
           '<input type="hidden" name="' + nombreCampo + '" value="' + gcEsc(valor || '') + '">' +
           '</div>';
}

/* Al salir: lo que quedó escrito se guarda como etiqueta, para que no se pierda. */
function gcSalirDePersonas(campo) {
    setTimeout(function () {
        gcCerrarBuscaGente();
        if (document.activeElement !== campo) gcPasarAEtiqueta(campo);
    }, 180);
}

/* Las cajas que vienen dibujadas desde PHP arrancan con su contador al día. */
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.gc-chips').forEach(gcSincronizarPersonas);
});

let gcCampoGente = null;    /* la casilla que está usando la lista */
let gcMarcado = -1;         /* opción resaltada con las flechas */

/* Ahora la casilla trae solo lo que se está escribiendo: la búsqueda usa todo. */
function gcTrozoQueSeEscribe(campo) {
    return { desde: 0, hasta: campo.value.length, texto: campo.value.trim() };
}

function gcCerrarBuscaGente() {
    const caja = document.getElementById('gcBuscaGente');
    if (caja) caja.classList.remove('abierto');
    gcCampoGente = null;
    gcMarcado = -1;
}

/* Deja la lista pegada debajo de la casilla. Va con position:fixed para que no
   la corte el scroll de la tabla. */
function gcUbicarBuscaGente(campo, caja) {
    const r = campo.getBoundingClientRect();
    caja.style.left = Math.max(8, Math.min(r.left, window.innerWidth - 348)) + 'px';
    caja.style.top = (r.bottom + 3) + 'px';
    caja.style.minWidth = Math.max(240, r.width) + 'px';
}

function gcBuscarGente(campo) {
    const caja = document.getElementById('gcBuscaGente');
    if (!caja || !GC_GENTE || !GC_GENTE.length) return;

    const trozo = gcTrozoQueSeEscribe(campo);
    const busca = gcNormalizar(trozo.texto);
    if (busca.length < 2) { gcCerrarBuscaGente(); return; }

    /* Primero los que empiezan con lo escrito, después los que lo contienen. */
    const empiezan = [];
    const contienen = [];
    for (const persona of GC_GENTE) {
        const nombre = gcNormalizar(persona.nombre);
        if (nombre.indexOf(busca) === 0) empiezan.push(persona);
        else if (nombre.indexOf(busca) !== -1) contienen.push(persona);
        if (empiezan.length >= 12) break;
    }
    const halladas = empiezan.concat(contienen).slice(0, 12);

    gcCampoGente = campo;
    gcMarcado = -1;
    if (!halladas.length) {
        /* No siempre va a una persona: puede ser "Casa Matriz" o un área. El aviso lo
           dice con lo que hay que hacer, no como un error. */
        caja.innerHTML = '<div class="gc-busca-nada">No es una persona del maestro.'
                       + ' <b>Aprieta Enter</b> y queda escrito así.</div>';
    } else {
        caja.innerHTML = halladas.map(function (p) {
            return '<button type="button" onclick="gcElegirPersona(this)" data-nombre="' + gcEsc(p.nombre) + '">'
                 + '<b>' + gcEsc(p.nombre) + '</b>'
                 + (p.area ? '<small>' + gcEsc(p.area) + '</small>' : '')
                 + '</button>';
        }).join('');
    }
    gcUbicarBuscaGente(campo, caja);
    caja.classList.add('abierto');
}

/* Escribe el nombre elegido en lugar del trozo que se estaba escribiendo. */
/* Al elegir de la lista, la persona se pega como etiqueta y la casilla queda en
   blanco, lista para buscar a la siguiente. */
function gcElegirPersona(boton) {
    const campo = gcCampoGente;
    if (!campo) return;
    const nombre = boton.getAttribute('data-nombre') || '';
    const caja = campo.closest('.gc-chips');

    if (caja) {
        gcAgregarPersona(caja, nombre);
        campo.value = '';
    } else {
        campo.value = nombre;   /* por si queda alguna casilla suelta */
    }

    gcCerrarBuscaGente();
    campo.focus();
    gcMarcarCambios();
}

/* Flechas para recorrer la lista, Enter para elegir, Esc para cerrarla. */
function gcTeclaEnGente(campo, e) {
    const caja = document.getElementById('gcBuscaGente');
    if (!caja || !caja.classList.contains('abierto') || gcCampoGente !== campo) return;
    const opciones = Array.from(caja.querySelectorAll('button'));
    if (!opciones.length) return;

    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        gcMarcado += (e.key === 'ArrowDown' ? 1 : -1);
        if (gcMarcado < 0) gcMarcado = opciones.length - 1;
        if (gcMarcado >= opciones.length) gcMarcado = 0;
        opciones.forEach(function (o, i) { o.classList.toggle('marcado', i === gcMarcado); });
        opciones[gcMarcado].scrollIntoView({ block: 'nearest' });
        return;
    }
    if (e.key === 'Enter' && gcMarcado >= 0) {
        e.preventDefault();
        gcElegirPersona(opciones[gcMarcado]);
        return;
    }
    if (e.key === 'Escape') {
        e.preventDefault();
        gcCerrarBuscaGente();
    }
}

/* ---------------------------------------------- leer la cotización en PDF */

let gcCotTimer = null;

function gcCerrarCotAviso() {
    const caja = document.getElementById('gcCotAviso');
    if (caja) caja.classList.remove('visible');
}

function gcAvisoCot(texto, mal) {
    const caja = document.getElementById('gcCotAviso');
    const cuerpo = document.getElementById('gcCotAvisoTexto');
    const icono = document.getElementById('gcCotAvisoIcono');
    if (!caja || !cuerpo) return;

    cuerpo.textContent = texto;
    caja.classList.toggle('mal', !!mal);
    caja.classList.add('visible');
    if (icono) icono.className = mal ? 'fas fa-triangle-exclamation' : 'fas fa-circle-info';

    if (gcCotTimer) clearTimeout(gcCotTimer);
    gcCotTimer = setTimeout(gcCerrarCotAviso, mal ? 15000 : 11000);
}

/*
   Manda el PDF a analizar_cotizacion.php (el mismo lector que usa Control de
   compras) y escribe en la fila lo que reconoció. Solo llena lo que está en
   blanco: nunca pisa algo escrito a mano. El usuario final no sale en ninguna
   cotización, así que ese siempre queda para ponerlo uno.
*/
function gcLeerCotizacion(input) {
    const archivo = input.files && input.files[0];
    const fila = input.closest('tr');
    const marca = input.closest('.gc-leer-cot');
    if (!archivo || !fila) return;

    if (!/\.pdf$/i.test(archivo.name)) {
        /* De una imagen no se saca texto y tampoco sirve de respaldo: se descarta. */
        input.value = '';
        gcMarcarCotizacionLista(marca, '');
        gcAvisoCot('De una imagen no se puede sacar el texto. Escribe los campos a mano.', true);
        return;
    }

    /* El PDF se queda en el campo a propósito: al guardar la fila se archiva como
       la cotización de ese proveedor, así no hay que subirlo otra vez en el anexo. */
    gcMarcarCotizacionLista(marca, archivo.name);
    gcProcesarCotizacion(archivo, fila, marca);
}

/* El botón deja de decir "Subir" y pasa a verde con el nombre del PDF: sin eso no
   se sabe si quedó cargado o no. */
function gcMarcarCotizacionLista(marca, nombre) {
    if (!marca) return;
    const texto = marca.querySelector('span');
    const icono = marca.querySelector('i');
    const listo = nombre !== '';
    marca.classList.toggle('gc-cot-lista', listo);
    if (texto) texto.textContent = listo ? 'Listo' : 'Subir';
    if (icono) icono.className = listo ? 'fas fa-check' : 'fas fa-file-arrow-up';
    marca.title = listo
        ? nombre + ' — al guardar queda archivada en el anexo de esta compra'
        : 'Elige el PDF de la cotización y esta fila se llena sola';
}

/*
   Un campo de archivo vacío igual cuenta para el tope de subidas del servidor
   (max_file_uploads). Deshabilitado no viaja, así el tope lo gastan solo los PDF
   que de verdad se eligieron.
*/
function gcSoltarArchivosVacios() {
    const vistos = {};
    document.querySelectorAll('#gcCuerpo input[type=file][name^="fila_cotizacion"]').forEach(function (inp) {
        const archivo = inp.files && inp.files[0];
        if (!archivo) { inp.disabled = true; return; }
        /*
           El mismo PDF repetido en varias filas se manda UNA sola vez: el
           servidor lo guarda y lo cuelga en todas las compras de esa cotización.
           Si se mandara repetido, cuatro notebooks gastarían cuatro subidas del
           tope de 20 que acepta el servidor.
        */
        const huella = archivo.name + '|' + archivo.size + '|' + archivo.lastModified;
        inp.disabled = vistos[huella] === true;
        vistos[huella] = true;
    });
}

function gcProcesarCotizacion(archivo, fila, marca) {
    if (!archivo || !fila) return;

    if (marca) marca.classList.add('leyendo');
    gcAvisoCot('Leyendo ' + archivo.name + '…');

    const cuerpo = new FormData();
    cuerpo.append('archivo', archivo);

    fetch('analizar_cotizacion.php', { method: 'POST', body: cuerpo, cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (res) {
            if (!res || !res.ok) {
                gcAvisoCot((res && res.error) ? res.error : 'No se pudo leer el PDF. Escribe los campos a mano.', true);
                return;
            }
            gcVolcarCotizacion(fila, res, archivo);
        })
        .catch(function () {
            gcAvisoCot('No se pudo leer el PDF. Escribe los campos a mano.', true);
        })
        .then(function () {
            if (marca) marca.classList.remove('leyendo');
        });
}

/* Las palabras cortas se buscan enteras: "pc" no tiene que calzar dentro de
   "pcie", ni "ups" dentro de "grupos". */
function gcTieneLaPalabra(texto, palabra) {
    if (palabra.length <= 4) return (' ' + texto + ' ').indexOf(' ' + palabra + ' ') !== -1;
    return texto.indexOf(palabra) !== -1;
}

/* Categoría a partir del nombre del producto. Es solo una sugerencia: queda
   escrita en el campo y se puede cambiar. */
function gcCategoriaDeProducto(texto) {
    const t = gcNormalizar(texto);
    if (t === '') return '';
    const reglas = [
        ['Notebook',   ['notebook', 'laptop', 'portatil', 'thinkpad', 'ideapad', 'macbook']],
        ['Monitor',    ['monitor', 'pantalla', 'display']],
        ['PC',         ['pc', 'computador', 'desktop', 'all in one', 'aio', 'thinkcentre',
                        'cpu', 'torre', 'slim']],
        ['Teclado',    ['teclado', 'keyboard']],
        ['Mouse',      ['mouse', 'raton']],
        ['Periférico', ['impresora', 'scanner', 'escaner', 'webcam', 'camara', 'audifono', 'parlante',
                        'docking', 'dock', 'hub', 'adaptador', 'cable', 'disco', 'ssd', 'memoria', 'ram',
                        'switch', 'router', 'ups', 'proyector', 'lector', 'fuente', 'cargador',
                        'bateria', 'mochila', 'maletin', 'soporte']],
        ['Insumo',     ['toner', 'tinta', 'cartucho', 'resma', 'papel', 'cinta', 'rotulador',
                        'rotulado', 'etiqueta', 'recarga', 'botella']],
    ];
    for (const regla of reglas) {
        for (const palabra of regla[1]) {
            if (gcTieneLaPalabra(t, palabra)) return regla[0];
        }
    }
    return '';
}

/*
   Nuestras propias empresas. La cotización viene dirigida a nosotros ("Señores
   TW LOGISTICA SPA"), así que el nombre del que recibe aparece en el documento
   igual que el del que cotiza, y el lector los confunde. Si sale una de estas,
   no es el proveedor.
*/
const GC_EMPRESAS_PROPIAS = ['treck', 'tw logistica'];

function gcEsNuestraEmpresa(nombre) {
    const n = gcNormalizar(nombre);
    if (n === '') return false;
    return GC_EMPRESAS_PROPIAS.some(function (propia) { return n.indexOf(propia) !== -1; });
}

/*
   El lector arrastra lo que quedó en la misma línea del PDF, porque la columna de
   al lado dice "Fono / Fax / E-Mail". Esas palabras no son parte del nombre.
*/
function gcLimpiarNombreProveedor(nombre) {
    const limpio = String(nombre || '')
        .replace(/\s+(fono|fax|e-?mail|mail|correo|tel[eé]fono|tel|direcci[oó]n|atenci[oó]n|se[ñn]ores?)\b.*$/i, '')
        .replace(/[\s,.;:\-]+$/, '');
    return limpio.trim();
}

/*
   El proveedor que escribe su nombre solamente en el logo del PDF: una imagen,
   sin texto que se pueda leer. Cuando eso pasa, el lector termina devolviendo el
   nombre de la empresa que RECIBE la cotización (Treck S.A. o TW Logística SPA,
   según a cuál venga dirigida), y hasta ahora ese caso siempre ha sido MTB.
   Si otro proveedor manda un PDF así, se distingue por el nombre del archivo,
   que se revisa ANTES que esta regla.
*/
const GC_PROVEEDOR_DEL_LOGO = 'MTB Computacion';

/* Devuelve el nombre tal como ya está escrito en las compras, para no repetir el
   mismo proveedor de varias formas. */
function gcComoYaSeEscribe(nombre) {
    const clave = gcNormalizar(nombre);
    const igual = (GC_PROVEEDORES || []).find(function (p) { return gcNormalizar(p) === clave; });
    return igual || nombre;
}

/*
   Con qué nombre queda el proveedor. Se decide entre tres pistas, en este orden:

   1) El nombre del archivo, si ahí aparece uno de los proveedores que ya se han
      usado. Es la pista más confiable: el PDF se guarda con el nombre del
      proveedor, y así además queda escrito igual que las veces anteriores.
   2) Lo que el lector sacó del texto, sin la basura de la línea de al lado.
   3) Si lo que salió es una empresa nuestra, el proveedor no está en el texto:
      va el del logo (ver GC_PROVEEDOR_DEL_LOGO).

   Si ninguna sirve queda vacío y se escribe a mano: mejor eso que un nombre
   equivocado.
*/
function gcProveedorDeLaCotizacion(datos, nombreArchivo) {
    const delArchivo = gcProveedorDelNombreArchivo(nombreArchivo);
    if (delArchivo !== '') return { nombre: delArchivo, deDonde: 'archivo' };

    const leido = gcLimpiarNombreProveedor(datos.proveedor);
    if (leido === '') return { nombre: '', deDonde: '' };

    if (!gcEsNuestraEmpresa(leido)) return { nombre: leido, deDonde: 'pdf' };

    return { nombre: gcComoYaSeEscribe(GC_PROVEEDOR_DEL_LOGO), deDonde: 'logo', enVezDe: leido };
}

/*
   Hay cotizaciones donde el nombre del proveedor está solamente en el logo, que
   es una imagen: por más que se lea el PDF, ese texto no existe (le pasa a las de
   MTB). Como último recurso se busca en el nombre del archivo alguno de los
   proveedores que ya se han usado, y se devuelve con la escritura que ya está
   guardada para no repetir el mismo proveedor de varias formas.
*/
function gcProveedorDelNombreArchivo(nombreArchivo) {
    const limpio = gcNormalizar(String(nombreArchivo || '').replace(/\.pdf$/i, ''));
    if (limpio === '') return '';

    let elegido = '';
    (GC_PROVEEDORES || []).forEach(function (prov) {
        const clave = gcNormalizar(prov);
        if (clave === '' || limpio.indexOf(clave) === -1) return;
        /* Con varios que calcen gana el nombre más largo, que es el más preciso
           ("MTB Computacion" antes que "MTB"). */
        if (clave.length > gcNormalizar(elegido).length) elegido = prov;
    });
    return elegido;
}

/*
   El usuario final no sale en ninguna cotización: es el único campo que siempre
   hay que escribir. Como el PDF llena todo el resto, es fácil pasarlo de largo,
   así que el campo queda latiendo hasta que se escribe algo.
*/
function gcAvisarUsuarioFinal(fila, enfocar) {
    const campo = fila.querySelector('[name^="fila_usuario"]');
    if (!campo || String(campo.value).trim() !== '') return;

    campo.classList.add('gc-falta');
    /* El aviso se pone una sola vez por campo, no una por cada PDF que se lea. */
    if (campo.dataset.avisoPuesto !== '1') {
        campo.dataset.avisoPuesto = '1';
        campo.addEventListener('input', function () {
            campo.classList.toggle('gc-falta', String(campo.value).trim() === '');
        });
    }
    if (enfocar) campo.focus();
}

/*
   Una cotización con dos productos se convierte en dos filas (pueden ser para
   personas distintas), pero es UN solo PDF: se le pasa el mismo archivo a cada
   fila para no tener que subirlo de nuevo en cada una.
*/
function gcPasarCotizacion(fila, archivo) {
    const campo = fila.querySelector('input[type=file][name^="fila_cotizacion"]');
    if (!campo || !archivo) return;
    try {
        const lista = new DataTransfer();
        lista.items.add(archivo);
        campo.files = lista.files;
        gcMarcarCotizacionLista(campo.closest('.gc-leer-cot'), archivo.name);
    } catch (e) {
        /* Si el navegador no deja copiarlo, queda el botón para subirlo a mano. */
    }
}

/* Escribe en la fila lo que devolvió el lector del PDF. */
function gcVolcarCotizacion(fila, res, archivo) {
    const nombreArchivo = archivo ? archivo.name : '';
    const d = res.datos || {};
    const items = Array.isArray(d.items) ? d.items : [];
    const puestos = [];
    const faltaron = [];
    const hoy = new Date().toISOString().slice(0, 10);

    const quien = gcProveedorDeLaCotizacion(d, nombreArchivo);
    const proveedor = quien.nombre;
    if (!proveedor) faltaron.push('el proveedor');
    if (!d.folio) faltaron.push('el N° de cotización');

    function campoDe(unaFila, prefijo) {
        return unaFila.querySelector('[name^="' + prefijo + '"]');
    }
    /* Escribe solo si el campo está vacío, para no pisar lo escrito a mano. */
    function poner(unaFila, prefijo, valor, comoSeLlama) {
        if (valor === '' || valor === null || valor === undefined) return;
        const campo = campoDe(unaFila, prefijo);
        if (!campo || String(campo.value).trim() !== '') return;
        campo.value = valor;
        if (comoSeLlama) puestos.push(comoSeLlama);
    }

    /* La fecha viene con la de hoy puesta por omisión: esa sí se reemplaza por la
       de la cotización, que es la que corresponde. Una escrita a mano no. */
    const campoFecha = campoDe(fila, 'fila_fecha');
    if (d.fecha && campoFecha && (campoFecha.value === '' || campoFecha.value === hoy)) {
        campoFecha.value = d.fecha;
        puestos.push('fecha');
    } else if (!d.fecha) {
        faltaron.push('la fecha');
    }

    poner(fila, 'fila_numero', d.folio, 'N° cotización');
    poner(fila, 'fila_proveedor', proveedor, 'proveedor');

    /*
       Una fila por producto de la cotización, con su cantidad. Las unidades NO se
       separan: cuatro notebooks son UNA compra de 4, con una sola OC y un solo
       anexo (la comparación con los otros proveedores es la misma para las
       cuatro). Las personas que las van a usar se anotan juntas en el usuario
       final, como ya se hacía en "Hector Oliva y Luis Burgos".

       El precio neto de cada fila es el TOTAL de esa fila (la columna "Total" de
       la cotización), no lo que cuesta una unidad.
    */
    const lineas = [];
    items.forEach(function (item) {
        const leido = parseInt(item.precio, 10);
        lineas.push({
            descripcion: item.descripcion,
            categoria: gcCategoriaDeProducto(item.descripcion),
            cantidad: Math.max(1, parseInt(item.cantidad, 10) || 1),
            total: (!isNaN(leido) && leido > 0) ? leido : null,
        });
    });

    /* La primera línea va en esta fila; cada una de las demás se lleva la suya. */
    let filaAnterior = fila;
    let filasExtra = 0;
    let conVariasUnidades = 0;
    const filasTocadas = [];
    lineas.forEach(function (linea, n) {
        const destino = (n === 0) ? fila : gcNuevaFilaDesdeMolde(filaAnterior);
        if (!destino) return;
        filasTocadas.push(destino);
        if (linea.cantidad > 1) conVariasUnidades++;
        /* Todas las filas quedan con el mismo PDF, la primera incluida. */
        gcPasarCotizacion(destino, archivo);
        if (n > 0) {
            filasExtra++;
            /* La fila recién nació de este mismo PDF: no hay nada escrito a mano
               que cuidar, así que la cabecera se copia tal cual (la fecha del
               molde viene con la de hoy y hay que reemplazarla). */
            const copiar = {
                fila_fecha: campoFecha ? campoFecha.value : '',
                fila_numero: d.folio || '',
                fila_proveedor: proveedor,
            };
            Object.keys(copiar).forEach(function (prefijo) {
                const campo = campoDe(destino, prefijo);
                if (campo && copiar[prefijo] !== '') campo.value = copiar[prefijo];
            });
        }
        filaAnterior = destino;

        /* La cantidad del molde viene en 1: esa se reemplaza, una escrita a mano no. */
        const campoCant = campoDe(destino, 'fila_cantidad');
        if (campoCant && (n > 0 || campoCant.value.trim() === '' || campoCant.value.trim() === '1')) {
            campoCant.value = linea.cantidad;
        }

        poner(destino, 'fila_producto', linea.descripcion, n === 0 ? 'detalle' : null);
        poner(destino, 'fila_categoria', linea.categoria);
        if (linea.total !== null) {
            poner(destino, 'fila_precio', gcMiles(String(linea.total)), n === 0 ? 'precio neto' : null);
        }
    });

    gcMarcarCambios();

    if (!items.length) faltaron.push('el detalle del producto');

    /* Lo demás quedó lleno solo, así que el usuario final es lo único que falta:
       late en cada fila que salió del PDF y el cursor queda en la primera. */
    if (puestos.length) {
        if (!filasTocadas.length) filasTocadas.push(fila);
        filasTocadas.forEach(function (unaFila, n) {
            gcAvisarUsuarioFinal(unaFila, n === 0);
        });
    }

    /* Se dice qué quedó puesto y qué no se pudo leer, para no dejarlo adivinando
       si el PDF se cargó o no. */
    let mensaje;
    if (puestos.length) {
        mensaje = 'Se llenó solo: ' + puestos.join(', ') + '.';
        if (filasExtra > 0) mensaje += ' Una fila por producto, todas con el mismo PDF.';
        if (faltaron.length) mensaje += ' No se pudo leer ' + faltaron.join(' ni ') + '.';
        if (quien.deDonde === 'archivo') {
            mensaje += ' El proveedor salió del nombre del archivo: revísalo.';
        } else if (quien.deDonde === 'logo') {
            mensaje += ' El proveedor no está en el texto del PDF (viene dirigido a '
                     + quien.enVezDe + '), puse ' + quien.nombre + ': revísalo.';
        }
        mensaje += ' Falta el usuario final'
                 + (conVariasUnidades > 0
                     ? ': son varias unidades en una sola compra, con una OC y un anexo, así que anota ahí a todos los que las van a usar'
                     : (filasExtra > 0 ? ' de cada fila' : ''))
                 + '. El PDF queda archivado en el anexo al guardar.';
    } else {
        mensaje = 'Del PDF no se pudo sacar nada nuevo (o ya lo tenías escrito). Complétalo a mano.';
    }
    if (res.aviso) mensaje += ' ' + res.aviso;
    gcAvisoCot(mensaje, puestos.length === 0);
}

/* ---------------------------------------------- dónde guardar */

function gcPedirDestino() {
    const filas = document.querySelectorAll('#gcCuerpo tr.gc-editando');
    if (!filas.length) return;

    /* Se valida antes de preguntar: si falta algo, se avisa acá y no se pierde
       el viaje al servidor. */
    for (const fila of filas) {
        const producto = fila.querySelector('input[name^="fila_producto"]');
        const fecha = fila.querySelector('input[name^="fila_fecha"]');
        if (producto && producto.value.trim() === '') {
            alert('Cada compra necesita el producto.');
            producto.focus();
            return;
        }
        if (fecha && fecha.value.trim() === '') {
            alert('Cada compra necesita la fecha.');
            fecha.focus();
            return;
        }
    }

    /* Si alguna de las filas ya estaba cargada al inventario, conviene decirlo
       antes de que elija "solo compras". */
    let yaEnBodega = 0;
    filas.forEach(function (fila) {
        const oculto = fila.querySelector('input[name^="fila_id"]');
        const id = oculto ? Number(oculto.value || 0) : 0;
        if (id > 0 && GC_EN_BODEGA.indexOf(id) !== -1) yaEnBodega++;
    });
    const aviso = document.getElementById('gcMenuAviso');
    if (aviso) {
        aviso.textContent = yaEnBodega > 0
            ? 'Con “solo en compras” se devuelve el stock que ya estaba sumado.' : '';
        aviso.classList.toggle('visible', yaEnBodega > 0);
    }

    const menu = document.getElementById('gcMenuGuardar');
    if (menu) {
        menu.classList.add('abierto');
        menu.setAttribute('aria-hidden', 'false');
    }
}

/* Descarta lo que se esté editando, volviendo a cargar la página. */
function gcCancelarCambios() {
    const filas = document.querySelectorAll('#gcCuerpo tr.gc-editando');
    if (!filas.length) return;
    if (!confirm('¿Descartar lo que escribiste? No se guarda nada.')) return;
    gcSaliendo = true;
    location.reload();
}

function gcGuardarCon(destino) {
    const campo = document.getElementById('gcDestino');
    if (campo) campo.value = destino;
    gcCerrarDestino();
    /* Se saca el aviso de "cambios sin guardar" para que no salte al salir. */
    gcSaliendo = true;
    gcSoltarArchivosVacios();
    document.getElementById('formGrilla').submit();
}

/*
   El anexo de una fila que todavía no está guardada: el anexo cuelga de la
   compra, así que primero hay que tenerla. En vez de obligar a guardar aparte,
   este botón guarda y vuelve con el anexo ya abierto.
*/
function gcAnexoDeFilaEnEdicion(boton) {
    const fila = boton.closest('tr');
    if (!fila) return;

    /* Lo mínimo para poder colgarle el anexo. */
    const producto = fila.querySelector('input[name^="fila_producto"]');
    const fecha = fila.querySelector('input[name^="fila_fecha"]');
    if (producto && producto.value.trim() === '') {
        alert('Escribe primero el producto y después le cargas el anexo.');
        producto.focus();
        return;
    }
    if (fecha && fecha.value.trim() === '') {
        alert('Falta la fecha de la compra.');
        fecha.focus();
        return;
    }

    const oculto = fila.querySelector('input[name^="fila_id"]');
    const clave = oculto ? oculto.name.replace('fila_id[', '').replace(']', '') : '';
    const campoClave = document.getElementById('gcAbrirAnexoClave');
    if (campoClave) campoClave.value = clave;

    /* Sin preguntar nada más: se guarda con el inventario incluido (lo normal) y
       la página vuelve con el anexo de esta compra abierto. Si había que dejarla
       solo en compras, se corrige después con el botón Guardar. */
    const destino = document.getElementById('gcDestino');
    if (destino) destino.value = 'ambos';
    gcSaliendo = true;
    gcSoltarArchivosVacios();
    document.getElementById('formGrilla').submit();
}

function gcCerrarDestino() {
    const menu = document.getElementById('gcMenuGuardar');
    if (!menu) return;
    menu.classList.remove('abierto');
    menu.setAttribute('aria-hidden', 'true');
}

/* Un clic en cualquier otra parte cierra el menú. */
document.addEventListener('click', function (e) {
    const ancla = document.querySelector('.gc-guardar-ancla');
    if (ancla && !ancla.contains(e.target)) gcCerrarDestino();
});

function gcPedirEliminar(id, boton) {
    const fila = boton ? boton.closest('tr') : null;
    let nombre = 'esta compra';
    if (fila) {
        try { nombre = (JSON.parse(fila.dataset.fila || '{}').producto || nombre); } catch (e) {}
    }
    if (!confirm('¿Seguro que quieres eliminar "' + nombre + '"?\n\n'
        + 'Si había sumado stock a bodega, se devuelve. '
        + 'La compra y su anexo quedan 30 días en la papelera por si hay que recuperarla.')) return;

    const campo = document.getElementById('gcEliminarId');
    const forma = document.getElementById('gcFormEliminar');
    if (!campo || !forma) return;
    campo.value = id;
    /* Sin esto, si había filas a medio escribir el navegador interrumpe el envío
       con su propio aviso de "vas a perder los cambios". */
    gcSaliendo = true;
    forma.submit();
}

/* Aviso antes de perder lo escrito, salvo cuando se está guardando a propósito. */
let gcSaliendo = false;
window.addEventListener('beforeunload', function (e) {
    if (!gcSaliendo && document.querySelectorAll('#gcCuerpo tr.gc-editando').length > 0) {
        e.preventDefault();
        e.returnValue = '';
    }
});

/* ---------------------------------------------- el anexo */

function gcFilaCotizacion(d, i) {
    d = d || {};
    const id = Number(d.id || 0);
    const tienePdf = String(d.archivo || '') !== '';
    const nombrePdf = String(d.nombre || '') !== '' ? d.nombre : 'ver cotización';

    /* Quien solo puede mirar ve la comparación como texto, con el PDF a mano. */
    if (!GC_PUEDE_EDITAR) {
        const enlace = tienePdf
            ? '<a class="gc-pdf-actual" href="descargar_gestion_compra.php?cot=' + id + '" target="_blank" rel="noopener">' +
                  '<i class="fas fa-file-pdf"></i> ' + gcEsc(nombrePdf) + '</a>'
            : '<span class="gc-nota">sin archivo</span>';
        return '<tr class="' + (Number(d.elegida) === 1 ? 'es-elegida' : '') + '">' +
            '<td class="cen">' + (Number(d.elegida) === 1
                ? '<span class="badge ok"><i class="fas fa-check"></i> elegido</span>' : '') + '</td>' +
            '<td><b>' + gcEsc(d.proveedor) + '</b></td>' +
            '<td>' + (String(d.numero || '') !== '' ? gcEsc(d.numero) : '<span class="gc-nota">sin número</span>') + '</td>' +
            '<td class="der gc-num">' + (String(d.precio || '') !== '' ? '$' + gcEsc(gcMiles(d.precio)) : '<span class="gc-nota">sin precio</span>') + '</td>' +
            '<td>' + enlace + '</td>' +
            '</tr>';
    }

    /* El PDF guardado no se puede borrar: es el respaldo de la comparación. Se
       puede reemplazar por otro, y el anterior queda en disco.

       El campo de archivo va escondido detrás de un botón chico: con el campo
       nativo al lado del PDF ya cargado no se entendía si había archivo o no. */
    const idElegido = 'gcElegidoCot' + i;
    const campoArchivo = '<label class="gc-subir" title="' +
            (tienePdf ? 'Subir otro archivo en reemplazo del actual' : 'Subir el PDF de esta cotización') + '">' +
            '<i class="fas fa-paperclip"></i> ' + (tienePdf ? 'Cambiar' : 'Subir') +
            '<input type="file" name="cot_pdf[' + i + ']" accept=".pdf,.jpg,.jpeg,.png" ' +
                'onchange="gcArchivoElegido(this, \'' + idElegido + '\')" hidden></label>';

    let pdf = '<span class="gc-pdf-celda">';
    if (tienePdf) {
        pdf += '<a class="gc-pdf-actual" href="descargar_gestion_compra.php?cot=' + id + '" target="_blank" rel="noopener" ' +
                   'title="' + gcEsc(nombrePdf) + '"><i class="fas fa-file-pdf"></i> ' + gcEsc(nombrePdf) + '</a>';
    } else {
        pdf += '<span class="gc-sin-pdf">sin archivo</span>';
    }
    pdf += campoArchivo + '<span class="gc-elegido" id="' + idElegido + '"></span></span>';

    return '<tr class="' + (Number(d.elegida) === 1 ? 'es-elegida' : '') + '">' +
        '<input type="hidden" name="cot_id[' + i + ']" value="' + id + '">' +
        '<td class="cen"><input type="radio" name="cot_elegida" value="' + i + '"' +
            (Number(d.elegida) === 1 ? ' checked' : '') + ' title="Se le compró a este"></td>' +
        '<td><input type="text" class="form-control" name="cot_proveedor[' + i + ']" value="' + gcEsc(d.proveedor) + '" '+'placeholder="Full computer" maxlength="180"></td>' +
        '<td><input type="text" class="form-control gc-numero" name="cot_numero[' + i + ']" value="' + gcEsc(d.numero) + '" ' +
            'placeholder="COT-1001" maxlength="60"></td>' +
        '<td class="der"><input type="text" class="form-control gc-precio" name="cot_precio[' + i + ']" ' +
            'value="' + gcEsc(gcMiles(d.precio)) + '" placeholder="759.900" inputmode="numeric" oninput="gcFormatearMiles(this)"></td>' +
        '<td>' + pdf + '</td>' +
        '<td><button type="button" class="gc-quitar" onclick="gcQuitarCotizacion(this)" title="Quitar esta línea">' +
            '<i class="fas fa-xmark"></i></button></td>' +
        '</tr>';
}

function gcAbrirAnexo(compraId) {
    const modal = document.getElementById('gcModalAnexo');
    const cuerpo = document.getElementById('gcAnexoCuerpo');
    if (!modal || !cuerpo) return;

    const compra = GC_COMPRAS.find(function (c) { return Number(c.id) === Number(compraId); }) || {};
    const sub = document.getElementById('gcAnexoSub');
    if (sub) {
        sub.textContent = (compra.producto || '') +
            (compra.cantidad ? ' · cantidad ' + compra.cantidad : '');
    }
    const campoId = document.getElementById('gcAnexoCompraId');
    if (campoId) campoId.value = compraId;

    /* El comprobante de esta compra, que se abre en otra pestaña. */
    const verPdf = document.getElementById('gcVerComprobante');
    if (verPdf) verPdf.href = 'comprobante_gestion_compra.php?id=' + Number(compraId);

    /* El motivo de la decisión, que va con la compra. */
    const campoMotivo = document.getElementById('gcMotivo');
    if (campoMotivo) campoMotivo.value = compra.motivo || '';

    /* Los adjuntos de la OC y la factura arrancan sin nada elegido. */
    ['gcElegidoOc', 'gcElegidoFactura'].forEach(function (id) {
        const el = document.getElementById(id);
        if (el) el.textContent = '';
    });
    document.querySelectorAll('#gcFormAnexo input[name="archivo_oc"], #gcFormAnexo input[name="archivo_factura"]')
        .forEach(function (inp) { inp.value = ''; });

    const enlaceArchivo = (contenedorId, tipo, ruta, rotulo) => {
        const cont = document.getElementById(contenedorId);
        if (!cont) return;
        cont.innerHTML = String(ruta || '') !== ''
            ? '<a class="gc-pdf-actual" href="descargar_gestion_compra.php?compra=' + Number(compraId) +
              '&tipo=' + tipo + '" target="_blank" rel="noopener"><i class="fas fa-file-pdf"></i> ver ' + rotulo + '</a>'
            : '<span class="gc-nota">sin archivo</span>';
    };
    enlaceArchivo('gcArchivoOcActual', 'oc', compra.archivo_oc, 'la OC');
    enlaceArchivo('gcArchivoFacturaActual', 'factura', compra.archivo_factura, 'la factura');

    const filas = GC_ANEXOS[compraId] || [];
    cuerpo.innerHTML = '';
    filas.forEach(function (f) {
        cuerpo.insertAdjacentHTML('beforeend', gcFilaCotizacion(f, gcIdx++));
    });

    if (GC_PUEDE_EDITAR) {
        /* El proveedor al que se le compró viene de la fila de la compra y se
           carga solo, ya marcado como elegido: lo único que queda por hacer es
           subirle el archivo. Los demás se agregan con el botón. */
        const proveedorCompra = String(compra.proveedor || '').trim();
        const yaEsta = filas.some(function (f) {
            return gcNormalizar(f.proveedor) === gcNormalizar(proveedorCompra);
        });

        if (proveedorCompra !== '' && !yaEsta) {
            cuerpo.insertAdjacentHTML('afterbegin', gcFilaCotizacion({
                proveedor: proveedorCompra,
                numero: compra.numero || '',
                precio: compra.precio || '',
                elegida: 1,
            }, gcIdx++));
        } else if (!filas.length) {
            /* Ni proveedor en la compra ni cotizaciones: una línea en blanco. */
            gcAgregarCotizacion();
        }
    }

    modal.classList.add('open');
    modal.setAttribute('aria-hidden', 'false');
}

/* Una línea en blanco para un proveedor al que no se le compró. El elegido no
   se agrega acá: viene solo desde la fila de la compra al abrir el anexo. */
function gcAgregarCotizacion() {
    const cuerpo = document.getElementById('gcAnexoCuerpo');
    if (!cuerpo) return;

    cuerpo.insertAdjacentHTML('beforeend', gcFilaCotizacion({}, gcIdx++));
    const ultima = cuerpo.lastElementChild;
    const foco = ultima ? ultima.querySelector('input[name^="cot_proveedor"]') : null;
    if (foco) foco.focus();
    gcRevisarTopeArchivos();
}

/* Quitar una línea: si ya estaba guardada, no se saca del DOM sino que se
   marca para borrar. Si la ausencia significara borrado, un envío recortado
   por el servidor borraría líneas que nadie tocó. */
function gcQuitarCotizacion(boton) {
    const fila = boton.closest('tr');
    if (!fila) return;
    const oculto = fila.querySelector('input[name^="cot_id"]');
    const id = oculto ? Number(oculto.value || 0) : 0;

    if (id > 0) {
        if (!confirm('¿Quitar esta cotización del anexo? Su archivo también se borra.')) return;
        const clave = oculto.name.replace('cot_id[', '').replace(']', '');
        fila.insertAdjacentHTML('beforeend',
            '<input type="hidden" name="cot_borrar[' + clave + ']" value="1">');
        fila.style.display = 'none';
    } else {
        fila.remove();
    }
    gcRevisarTopeArchivos();
}

/* Avisa antes de topar con los límites del servidor, que recortan el envío
   sin dar error. */
function gcRevisarTopeArchivos() {
    const aviso = document.getElementById('gcAnexoAviso');
    if (!aviso) return;
    const visibles = document.querySelectorAll('#gcAnexoCuerpo tr:not([style*="display: none"]) input[type=file]').length;
    if (GC_TOPE_ARCHIVOS > 0 && visibles > GC_TOPE_ARCHIVOS - 2) {
        aviso.textContent = 'Vas en ' + visibles + ' líneas con archivo y el servidor acepta hasta '
            + GC_TOPE_ARCHIVOS + ' por envío. Guarda lo que tienes y sigue en una segunda vuelta.';
        aviso.style.display = 'block';
    } else {
        aviso.style.display = 'none';
    }
}

function gcValidarAnexo(evento) {
    const filas = document.querySelectorAll('#gcAnexoCuerpo tr');
    let conDatos = 0;
    let pesoTotal = 0;

    for (const fila of filas) {
        if (fila.style.display === 'none') continue;
        const prov = fila.querySelector('input[name^="cot_proveedor"]');
        const archivo = fila.querySelector('input[type=file]');
        const tieneArchivoNuevo = archivo && archivo.files && archivo.files.length > 0;
        if (tieneArchivoNuevo) pesoTotal += archivo.files[0].size;

        const idOculto = fila.querySelector('input[name^="cot_id"]');
        const guardada = idOculto && Number(idOculto.value || 0) > 0;
        const escrito = prov && prov.value.trim() !== '';

        if (escrito || guardada || tieneArchivoNuevo) conDatos++;
        if ((guardada || tieneArchivoNuevo) && !escrito) {
            evento.preventDefault();
            alert('Cada línea del anexo necesita el nombre del proveedor.');
            if (prov) prov.focus();
            return false;
        }
    }

    if (conDatos === 0) {
        evento.preventDefault();
        alert('Escribe al menos un proveedor cotizado, o cierra el anexo con Cancelar.');
        return false;
    }

    /* post_max_size incluye todo el envío junto: pasarse deja $_POST vacío. */
    if (pesoTotal > 34 * 1024 * 1024) {
        evento.preventDefault();
        alert('Los archivos suman ' + Math.round(pesoTotal / 1048576) + ' MB y el servidor acepta '
            + '<?= h(ini_get('post_max_size')) ?> por envío contando todo junto.\n\n'
            + 'Sube unos ahora y el resto en una segunda vuelta.');
        return false;
    }
    return true;
}

/* Muestra el nombre del archivo recién elegido, ya que el input va escondido. */
function gcArchivoElegido(input, idDestino) {
    const destino = document.getElementById(idDestino);
    if (!destino) return;
    const nombre = (input && input.files && input.files.length) ? input.files[0].name : '';
    destino.textContent = nombre !== '' ? nombre : '';
}

function gcCerrarAnexo() {
    const modal = document.getElementById('gcModalAnexo');
    if (!modal) return;
    modal.classList.remove('open');
    modal.setAttribute('aria-hidden', 'true');
}

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') gcCerrarAnexo();
});

document.getElementById('gcModalAnexo')?.addEventListener('click', function (e) {
    if (e.target === this) gcCerrarAnexo();
});

/* La lista de personas va con position:fixed, así que si la página o la tabla se
   mueven hay que reubicarla; si no, quedaría flotando lejos de su casilla. */
['scroll', 'resize'].forEach(function (evento) {
    window.addEventListener(evento, function () {
        const caja = document.getElementById('gcBuscaGente');
        if (!caja || !caja.classList.contains('abierto') || !gcCampoGente) return;
        gcUbicarBuscaGente(gcCampoGente, caja);
    }, true);
});

/* Si se vuelve de guardar el anexo, se reabre para ver el resultado. */
document.addEventListener('DOMContentLoaded', function () {
    <?php if ($anexoAbrir > 0): ?>
    gcAbrirAnexo(<?= $anexoAbrir ?>);
    /*
       Y se saca el "anexo=" de la dirección. Si queda ahí, cada vez que se
       recarga la página el anexo se vuelve a abrir solo, incluso después de
       haberlo cerrado.
    */
    if (window.history && history.replaceState) {
        const url = new URL(window.location.href);
        url.searchParams.delete('anexo');
        history.replaceState(null, '', url.pathname + (url.search === '?' ? '' : url.search) + url.hash);
    }
    <?php endif; ?>
    gcMarcarCambios();
});
</script>
<?php /* =========================================================
         EL TABLERO DE "POR COMPRAR"
         El reloj en vivo, el cambio de estado y la puesta al día cada medio
         minuto salen de tablero_lib.php: es el mismo código del tablero de
         tareas de la portada.
         ========================================================= */ ?>
<script>
<?php tableroScript('gestion_compras.php'); ?>

/* Abrir y cerrar el tablero. Queda anotado en la dirección (#tablero-compras)
   para que al agregar una compra la página vuelva con el tablero abierto. */
function gcAbrirTablero(){
    const caja = document.getElementById('gcTableroCompras');
    if (!caja) return;
    caja.classList.add('open');
    caja.setAttribute('aria-hidden', 'false');
    const campo = caja.querySelector('.campo-titulo');
    if (campo) campo.focus();
}

function gcCerrarTablero(){
    const caja = document.getElementById('gcTableroCompras');
    if (!caja) return;
    caja.classList.remove('open');
    caja.setAttribute('aria-hidden', 'true');
    /* Se saca el ancla, si no queda abierto para siempre al recargar. */
    if (location.hash === '#tablero-compras') {
        history.replaceState(null, '', location.pathname + location.search);
    }
}

/* Se abre solo cuando la página vuelve de guardar algo del tablero. */
if (location.hash === '#tablero-compras') gcAbrirTablero();

/* =========================================================
   DE "POR COMPRAR" A LA COMPRA DE VERDAD

   Marcar Comprada en el tablero no es el final: ahí recién empieza el papeleo.
   Al marcarla se pregunta si se registra ahora, y si se dice que sí aparece
   arriba de la grilla una fila nueva ya escrita con lo que había en el tablero
   (el producto, la cantidad y para quién va). Lo que falta —proveedor, N° de
   cotización, precio y fecha— lo llena solo el botón "Subir" al elegir el PDF
   de la cotización, y el botón de la balanza carga las demás cotizaciones.

   Esta función la llama tablero_lib.php cada vez que se cambia un estado. En la
   portada no existe, así que el tablero de tareas sigue igual que siempre.
   ========================================================= */
function tableroAlCambiarEstado(fila, estado) {
    if (estado !== 'listo' || !fila) return;

    /* Solo quien puede escribir en la grilla registra compras. */
    if (!document.body.classList.contains('modo-admin')) return;

    const tituloCelda = fila.querySelector('.col-tarea b');
    const titulo = tituloCelda ? tituloCelda.textContent.trim() : '';
    if (titulo === '') return;

    /* Las celdas del tablero: 0 = #, 1 = compra, 2 = pedida por, 3 = para quién. */
    const para = fila.children[3] ? fila.children[3].textContent.trim() : '';
    const detalle = fila.dataset.descripcion || '';

    if (!confirm('Marcaste "' + titulo + '" como comprada.\n\n' +
                 '¿La registras ahora en la grilla para subir la cotización?')) {
        return;
    }

    gcCerrarTablero();
    gcRegistrarDesdeTablero(titulo, para, detalle);
}

/*
   Deja una fila nueva arriba de la grilla con lo que ya se sabe.

   La cantidad sale del propio nombre cuando empieza con un número, que es como
   se anota en el tablero: "2 Notebook Antofagasta" queda como cantidad 2 y
   producto "Notebook Antofagasta". Si no empieza con número, la cantidad queda
   en 1 y el nombre entero pasa como producto.
*/
function gcRegistrarDesdeTablero(titulo, para, detalle) {
    gcAgregarFila();

    const cuerpo = document.getElementById('gcCuerpo');
    const fila = cuerpo ? cuerpo.firstElementChild : null;
    if (!fila) return;

    let cantidad = '1';
    let producto = titulo;
    const conNumero = titulo.match(/^\s*(\d{1,4})\s+(.+)$/);
    if (conNumero) {
        cantidad = conNumero[1];
        producto = conNumero[2].trim();
    }

    const campoProducto = fila.querySelector('input[name^="fila_producto"]');
    if (campoProducto) campoProducto.value = producto;

    const campoCantidad = fila.querySelector('input[name^="fila_cantidad"]');
    if (campoCantidad) campoCantidad.value = cantidad;

    /* Para quién va: cada nombre queda como su etiqueta, igual que si se hubieran
       buscado a mano. Si es un área o una sucursal ("Diseño", "Casa Matriz")
       también sirve: la etiqueta queda con lo que se escribió. */
    const cajaPersonas = fila.querySelector('.gc-chips');
    if (cajaPersonas && para !== '' && para !== '—') {
        gcSepararNombres(para).forEach(function (nombre) {
            gcAgregarPersona(cajaPersonas, nombre);
        });
    }

    /* La fila queda a la vista y el foco en el proveedor, que es lo primero que
       falta. Igual lo más rápido es apretar "Subir" y dejar que el PDF llene todo. */
    fila.scrollIntoView({block: 'center', behavior: 'smooth'});
    const campoProveedor = fila.querySelector('input[name^="fila_proveedor"]');
    if (campoProveedor) campoProveedor.focus();

    /* El botón de la cotización parpadea un rato, para que se vea que ese es el
       camino corto. */
    const marcaCot = fila.querySelector('.gc-leer-cot');
    if (marcaCot) {
        marcaCot.classList.add('gc-cot-llamando');
        setTimeout(function () { marcaCot.classList.remove('gc-cot-llamando'); }, 6000);
    }

    let aviso = 'Se agregó "' + producto + '" a la grilla. Aprieta Subir y elige el PDF de la cotización: ' +
                'el proveedor, el N° y el precio se llenan solos. Con la balanza cargas las demás cotizaciones.';
    if (detalle !== '') aviso += ' Lo que anotaste en el tablero: ' + detalle;
    if (typeof gcAvisoCot === 'function') gcAvisoCot(aviso, false);

    if (typeof gcMarcarCambios === 'function') gcMarcarCambios();
}

/* =========================================================
   EL SELECTOR DE ESTADO DEL TABLERO DE COMPRAS

   El desplegable del navegador pinta la opción elegida con el azul de Windows y
   eso no se puede cambiar con CSS. Entonces el desplegable de verdad queda
   escondido —el motor del tablero sigue guardando con él— y acá se maneja el
   botón que se ve y la lista de colores que se abre.

   La lista es una sola para todo el tablero y va pegada al body: si fuera hija
   de la celda, el scroll del listado la cortaría.
   ========================================================= */
const GC_ESTADOS = <?= json_encode(estadosCompraTablero(), JSON_UNESCAPED_UNICODE) ?>;

/* De qué fila es la lista que está abierta. */
let gcEstadoAbiertoEn = null;

function gcCajaEstados() {
    let caja = document.getElementById('gcEstadoLista');
    if (caja) return caja;

    caja = document.createElement('div');
    caja.id = 'gcEstadoLista';
    Object.keys(GC_ESTADOS).forEach(function (valor) {
        const op = document.createElement('button');
        op.type = 'button';
        op.className = 'gc-estado-op estado-' + valor;
        op.dataset.valor = valor;
        op.textContent = GC_ESTADOS[valor];
        op.addEventListener('click', function () { gcElegirEstado(valor); });
        caja.appendChild(op);
    });
    document.body.appendChild(caja);
    return caja;
}

function gcAbrirEstado(btn) {
    const cel = btn ? btn.closest('.gc-estado') : null;
    if (!cel) return;

    /* Apretar el mismo botón otra vez la cierra. */
    if (gcEstadoAbiertoEn === cel) { gcCerrarEstados(); return; }

    const sel = cel.querySelector('.select-estado-tarea');
    const caja = gcCajaEstados();

    /* Se marca en qué estado está ahora, para ponerle el tilde. */
    caja.querySelectorAll('.gc-estado-op').forEach(function (op) {
        op.classList.toggle('es-actual', sel && op.dataset.valor === sel.value);
    });

    /* Se ubica debajo del botón, y si no cabe abajo se pone arriba. */
    caja.classList.add('abierta');
    const r = btn.getBoundingClientRect();
    const alto = caja.offsetHeight;
    const ancho = caja.offsetWidth;
    let top = r.bottom + 4;
    if (top + alto > window.innerHeight - 8) top = Math.max(8, r.top - alto - 4);
    let left = r.left;
    if (left + ancho > window.innerWidth - 8) left = Math.max(8, window.innerWidth - ancho - 8);
    caja.style.top = top + 'px';
    caja.style.left = left + 'px';

    gcEstadoAbiertoEn = cel;
}

function gcCerrarEstados() {
    const caja = document.getElementById('gcEstadoLista');
    if (caja) caja.classList.remove('abierta');
    gcEstadoAbiertoEn = null;
}

/* Se eligió un estado: se lo pasa al desplegable escondido y el motor lo guarda. */
function gcElegirEstado(valor) {
    const cel = gcEstadoAbiertoEn;
    gcCerrarEstados();
    if (!cel) return;

    const sel = cel.querySelector('.select-estado-tarea');
    if (!sel || sel.value === valor) return;

    sel.value = valor;
    gcPintarEstadoDeLaFila(cel.closest('.fila-tarea'), valor);
    cambiarEstadoTareaDesdeGrilla(sel);
}

/* El texto del botón, según en qué va la fila. */
function gcPintarEstadoDeLaFila(fila, estado) {
    if (!fila) return;
    const texto = fila.querySelector('.gc-estado-texto');
    if (texto && GC_ESTADOS[estado]) texto.textContent = GC_ESTADOS[estado];
}

/*
   Lo llama tablero_lib.php cada vez que una fila cambia de estado, venga del
   clic o de la puesta al día que corre sola cada medio minuto. Así el botón
   nunca queda diciendo algo viejo.
*/
function tableroAlPintarEstado(fila, estado) {
    gcPintarEstadoDeLaFila(fila, estado);
}

/* Se cierra al apretar afuera, con Escape, o al mover la rueda del listado. */
document.addEventListener('click', function (e) {
    if (!gcEstadoAbiertoEn) return;
    if (e.target.closest('#gcEstadoLista') || e.target.closest('.gc-estado')) return;
    gcCerrarEstados();
});
document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') gcCerrarEstados();
});
window.addEventListener('scroll', gcCerrarEstados, true);
window.addEventListener('resize', gcCerrarEstados);

/* Apretar afuera del recuadro, o Escape, lo cierra. */
document.getElementById('gcTableroCompras')?.addEventListener('click', e => {
    if (e.target.id === 'gcTableroCompras') gcCerrarTablero();
});
document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && document.getElementById('gcTableroCompras')?.classList.contains('open')) gcCerrarTablero();
});
</script>
</body>
</html>
