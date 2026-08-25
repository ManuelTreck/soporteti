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

// ==========================================================================
// ACCIONES (POST). Patrón PRG: se guarda y se redirige, así F5 no repite.
// ==========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bloquearSiNoAdmin();
    $accion = (string)($_POST['accion'] ?? '');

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
        $topeArchivos = (int)ini_get('max_file_uploads');
        if (is_array($campoCot) && is_array($campoCot['name'] ?? null)
            && $topeArchivos > 0 && count($campoCot['name']) > $topeArchivos) {
            volverGc('error', 'Demasiadas cotizaciones de una vez (el servidor acepta ' . $topeArchivos . '). Guarda por tandas.');
        }

        $tocadas = [];
        $guardadas = [];
        $conCotizacion = [];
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
        'listo'        => 'Comprada',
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

        .gc-anexo-btn { display:inline-flex; align-items:center; gap:4px; height:22px; padding:0 8px; border:1px solid #cfd6de; border-radius:5px; background:#fff; color:#374151; font-family:inherit; font-size:10px; font-weight:900; cursor:pointer; }
        .gc-anexo-btn:hover:not(:disabled) { border-color:var(--yellow); background:#fffdf3; color:#111; }
        .gc-anexo-btn.tiene { border-color:#bfdbfe; background:#eff6ff; color:#1d4ed8; }
        .gc-anexo-btn:disabled { opacity:.45; cursor:not-allowed; }
        .gc-quitar-fila { width:22px; height:22px; border:0; border-radius:5px; background:#fee2e2; color:#dc2626; cursor:pointer; display:inline-flex; align-items:center; justify-content:center; font-size:10px; }
        .gc-quitar-fila:hover { background:#dc2626; color:#fff; }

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
        <section class="maestro gc-principal">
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
                                   oninput="gcFiltrar(this.value)"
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

                        <?php if ($puedeEditar): ?>
                            <button type="button" class="gc-agregar admin-only" onclick="gcAgregarFila()">
                                <i class="fas fa-plus"></i> Agregar compra
                            </button>
                        <?php endif; ?>
                    </div>
                </div>

            <?php /* Recién acá empieza el formulario que guarda la grilla. Va como
                     multipart porque la cotización en PDF viaja con su fila. */ ?>
            <form method="POST" id="formGrilla" autocomplete="off" enctype="multipart/form-data">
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
                                    <?php /* El botón dice en palabras qué hay: cuántas cotizaciones
                                             tiene guardadas, o que todavía no tiene ninguna. */ ?>
                                    <?php $nCot = count($anexoFilas); ?>
                                    <button type="button"
                                            class="gc-anexo-btn <?= $nCot ? 'tiene' : '' ?>"
                                            onclick="gcAbrirAnexo(<?= $idC ?>)"
                                            title="<?= $nCot
                                                ? 'Ver las ' . $nCot . ' cotizaciones que se compararon'
                                                    . ($tieneElegida ? ' (ya está marcado a quién se le compró)' : ' (falta marcar a quién se le compró)')
                                                : 'Cargar las cotizaciones de los proveedores y la OC' ?>">
                                        <?php if ($nCot): ?>
                                            <i class="fas fa-file-lines"></i> Ver <?= $nCot ?>
                                        <?php else: ?>
                                            <i class="fas fa-plus"></i> Cargar
                                        <?php endif; ?>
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
    gcFiltrar('');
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
