<?php
/*
   MAESTRO DE ANEXOS TELEFONICOS

   La tabla anexos_maestro es el catalogo: los 200 anexos que existen, con su
   sucursal, la MAC del aparato y si estan ocupados. Quien lo tiene de verdad
   sale de usuarios.anexo, asi que la pantalla cruza las dos cosas y avisa
   cuando no calzan.

   Las reglas de "ocupado / disponible" no se escriben aca: viven en
   anexos_estado.php, que es el mismo archivo que usan usuarios.php y el mapa.
   Si se escribieran de nuevo, cada pantalla podria decir algo distinto.
*/
require 'conexion.php';
require 'auth.php';
require 'anexos_estado.php';
require_once 'anexos_importar.php';   /* actualizar el catálogo desde la planilla "Anexos Contact Center" */

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function textoAnexo($valor, int $max): string {
    $valor = trim((string)($valor ?? ''));
    return function_exists('mb_substr') ? mb_substr($valor, 0, $max, 'UTF-8') : substr($valor, 0, $max);
}

/* El catalogo entro desde un CSV en junio; la tabla se asegura por si el
   sistema se instala limpio. */
function asegurarTablaAnexos(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS anexos_maestro (
            id INT AUTO_INCREMENT PRIMARY KEY,
            anexo VARCHAR(50) NOT NULL,
            estado_excel VARCHAR(50) DEFAULT NULL,
            nombre_excel VARCHAR(190) DEFAULT NULL,
            sucursal VARCHAR(150) DEFAULT NULL,
            mac VARCHAR(80) DEFAULT NULL,
            observacion TEXT DEFAULT NULL,
            fecha_importacion DATETIME DEFAULT NULL,
            actualizado_en DATETIME DEFAULT NULL,
            KEY idx_anexo (anexo),
            KEY idx_sucursal (sucursal)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    /* El número completo, los correos de quienes lo usan y si es compartido. */
    asegurarColumnasAnexos($pdo);
}

try {
    asegurarTablaAnexos($pdo);
} catch (Throwable $e) {
    die('Error preparando el maestro de anexos: ' . h($e->getMessage()));
}

$puedeEditar = esAdmin();

/* =========================================================
   QUIEN TIENE CADA ANEXO, EN UNA SOLA CONSULTA

   quienTieneElAnexo() de anexos_estado.php pregunta de a uno, y con 200 anexos
   serian 200 consultas. Aca se trae todo junto con la MISMA regla: por numero,
   y sin contar a las personas bloqueadas, porque si alguien ya no trabaja aca
   su anexo tiene que volver a quedar disponible.
   ========================================================= */
function duenosDeAnexos(PDO $pdo): array {
    $duenos = [];
    try {
        $sql = "
            SELECT TRIM(COALESCE(anexo, '')) AS anexo,
                   TRIM(COALESCE(nombre, '')) AS nombre,
                   TRIM(COALESCE(area, '')) AS area,
                   TRIM(COALESCE(sucursal, '')) AS sucursal,
                   TRIM(COALESCE(correo, '')) AS correo
            FROM usuarios
            WHERE TRIM(COALESCE(anexo, '')) <> ''
              AND TRIM(COALESCE(nombre, '')) <> ''
              AND (
                    bloqueado IS NULL
                    OR TRIM(bloqueado) = ''
                    OR LOWER(TRIM(bloqueado)) IN ('no', '0', 'activo')
              )
            ORDER BY nombre ASC
        ";
        foreach ($pdo->query($sql) as $fila) {
            $num = numeroAnexo($fila['anexo']);
            if ($num === '') continue;
            /* Si dos personas quedaron con el mismo anexo, se guardan las dos
               para poder avisarlo en la fila. */
            $duenos[$num][] = $fila;
        }
    } catch (Throwable $e) {
        /* Sin el cruce la pantalla sigue sirviendo: muestra el catalogo. */
    }
    return $duenos;
}

$mensaje = '';
$tipoMensaje = 'ok';
/* El anexo que hay que volver a abrir si asignarlo falló, y con qué. */
$abrirAnexo = 0;
$abrirCon = [];
/* Lo que cambiaría la planilla, para mostrarlo antes de aplicarlo. */
$vistaPrevia = null;

/* =========================================================
   GUARDAR / ELIMINAR
   ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bloquearSiNoAdmin();
    $accion = $_POST['accion'] ?? '';

    if ($accion === 'guardar') {
        $id     = (int)($_POST['id'] ?? 0);
        $anexo  = numeroAnexo($_POST['anexo'] ?? '');
        $suc    = textoAnexo($_POST['sucursal'] ?? '', 150);
        $mac    = textoAnexo($_POST['mac'] ?? '', 80);
        $obs    = textoAnexo($_POST['observacion'] ?? '', 1000);
        $numTel = substr(preg_replace('/\D/', '', (string)($_POST['numero'] ?? '')), 0, 30);
        $compartido = !empty($_POST['compartido']) ? 1 : 0;

        if ($anexo === '') {
            $mensaje = 'Escribe el número del anexo.';
            $tipoMensaje = 'bad';
        } else {
            try {
                /* Un anexo no puede estar dos veces en el catálogo: si estuviera,
                   el mapa y el listado de usuarios no sabrían cuál mirar. */
                $rep = $pdo->prepare("
                    SELECT COUNT(*) FROM anexos_maestro
                    WHERE CAST(TRIM(COALESCE(anexo,'')) AS UNSIGNED) = CAST(? AS UNSIGNED)
                      AND id <> ?
                ");
                $rep->execute([$anexo, $id]);
                if ((int)$rep->fetchColumn() > 0) {
                    throw new RuntimeException('El anexo ' . $anexo . ' ya está en el catálogo.');
                }

                if ($id > 0) {
                    $pdo->prepare("
                        UPDATE anexos_maestro
                        SET anexo = ?, numero = ?, compartido = ?, sucursal = ?, mac = ?, observacion = ?, actualizado_en = NOW()
                        WHERE id = ?
                    ")->execute([$anexo, $numTel !== '' ? $numTel : null, $compartido, $suc, $mac, $obs, $id]);
                    $mensaje = 'Anexo ' . $anexo . ' actualizado.';
                } else {
                    $pdo->prepare("
                        INSERT INTO anexos_maestro (anexo, numero, compartido, estado_excel, sucursal, mac, observacion, fecha_importacion, actualizado_en)
                        VALUES (?, ?, ?, 'LIBRE', ?, ?, ?, NOW(), NOW())
                    ")->execute([$anexo, $numTel !== '' ? $numTel : null, $compartido, $suc, $mac, $obs]);
                    $mensaje = 'Anexo ' . $anexo . ' agregado al catálogo.';
                }

                /* El estado no se escribe a mano. Si alguien lo tiene en Usuarios, se
                   recalcula con la misma función que usan las otras pantallas. Si
                   nadie lo tiene ahí, se deja lo que dice el catálogo: viene de la
                   planilla de anexos, que es la más precisa, y guardar la MAC no
                   tiene por qué borrar a quién está entregado. */
                if (quienTieneElAnexo($pdo, $anexo) !== '') sincronizarAnexos($pdo, [$anexo]);
            } catch (Throwable $e) {
                $mensaje = $e->getMessage();
                $tipoMensaje = 'bad';
            }
        }
    }

    /* La planilla de anexos: primero se lee y se muestra qué cambiaría. No se
       guarda nada todavía: lo leído queda en un archivo temporal con una clave,
       y "Aplicar" usa esa clave. */
    if ($accion === 'importar_revisar') {
        try {
            $arch = $_FILES['planilla'] ?? null;
            if (!is_array($arch) || (int)($arch['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$arch['tmp_name'])) {
                throw new RuntimeException('No llegó la planilla. Elige el archivo y vuelve a intentar.');
            }
            $ext = strtolower(pathinfo((string)$arch['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['xlsx', 'csv', 'txt'], true)) {
                throw new RuntimeException('La planilla tiene que ser Excel (.xlsx) o CSV.');
            }
            $lectura = leerPlanillaAnexos((string)$arch['tmp_name'], $ext);
            if (!$lectura['filas']) throw new RuntimeException('La planilla no trae anexos debajo de los títulos.');

            /* Los nombres del maestro de usuarios activos, para saber si un nombre
               suelto es una persona o un puesto. */
            $nombresUsuarios = [];
            foreach ($pdo->query("SELECT nombre FROM usuarios WHERE TRIM(COALESCE(nombre, '')) <> ''
                                    AND (bloqueado IS NULL OR TRIM(bloqueado) = '' OR LOWER(TRIM(bloqueado)) IN ('no', '0', 'activo'))") as $u) {
                $nombresUsuarios[claveNombreAnexo((string)$u['nombre'])] = true;
            }
            $nuevos = prepararImportacionAnexos($lectura['filas'], $nombresUsuarios);
            $token = bin2hex(random_bytes(12));
            file_put_contents(sys_get_temp_dir() . '/anexos_planilla_' . $token . '.json', json_encode([
                'nuevos' => $nuevos, 'archivo' => basename((string)$arch['name']), 'creado' => time(),
            ], JSON_UNESCAPED_UNICODE));
            $vistaPrevia = [
                'token' => $token,
                'archivo' => basename((string)$arch['name']),
                'hoja' => $lectura['hoja'],
                'filas' => count($lectura['filas']),
                'anexos' => count($nuevos),
                'comparacion' => compararImportacionAnexos($pdo, $nuevos),
            ];
        } catch (Throwable $e) {
            $mensaje = 'No se pudo leer la planilla: ' . $e->getMessage();
            $tipoMensaje = 'bad';
        }
    }

    if ($accion === 'importar_aplicar') {
        try {
            $token = preg_replace('/[^a-f0-9]/', '', (string)($_POST['token'] ?? ''));
            $ruta = sys_get_temp_dir() . '/anexos_planilla_' . $token . '.json';
            $datos = ($token !== '' && is_file($ruta)) ? json_decode((string)file_get_contents($ruta), true) : null;
            if (!is_array($datos) || time() - (int)($datos['creado'] ?? 0) > 3600) {
                throw new RuntimeException('La revisión ya no está vigente. Vuelve a subir la planilla.');
            }
            $r = aplicarImportacionAnexos($pdo, (array)$datos['nuevos']);
            @unlink($ruta);
            $mensaje = 'Catálogo actualizado con «' . $datos['archivo'] . '»: ' . $r['actualizados'] . ' anexo(s) al día'
                     . ($r['agregados'] ? ' y ' . $r['agregados'] . ' nuevo(s)' : '') . '.';
        } catch (Throwable $e) {
            $mensaje = 'No se pudo aplicar la planilla: ' . $e->getMessage();
            $tipoMensaje = 'bad';
        }
    }

    /* Enlazar con Usuarios: a cada ficha se le pone el anexo que le da la planilla.
       Lo marcado en la revisión llega en claves[]; el plan se vuelve a armar con
       los datos de este momento y se hace solo lo que siga valiendo. */
    if ($accion === 'enlazar_aplicar') {
        try {
            $claves = array_values(array_filter(array_map('strval', (array)($_POST['claves'] ?? []))));
            if (!$claves) throw new RuntimeException('No quedó nada marcado.');
            $r = aplicarEnlaceAnexos($pdo, $claves);
            $partes = [];
            if ($r['pon'])      $partes[] = $r['pon'] . ' persona(s) con su anexo en la ficha';
            if ($r['cambia'])   $partes[] = $r['cambia'] . ' cambio(s) de anexo';
            if ($r['cat'])      $partes[] = $r['cat'] . ' anexo(s) del catálogo a nombre de quien lo tiene';
            if ($r['suc'])      $partes[] = $r['suc'] . ' compartido(s) enlazado(s) a su sucursal';
            if ($r['quitados']) $partes[] = 'a ' . $r['quitados'] . ' ficha(s) se les quitó un anexo que era de otra persona';
            $mensaje = 'Anexos enlazados con Usuarios: ' . ($partes ? implode(', ', $partes) : 'no hubo cambios') . '.'
                     . ($r['ya_no'] ? ' ' . $r['ya_no'] . ' ya no se aplicaron porque algo cambió entre la revisión y ahora.' : '');
        } catch (Throwable $e) {
            $mensaje = 'No se pudo enlazar: ' . $e->getMessage();
            $tipoMensaje = 'bad';
        }
    }

    /* Entregar un libre desde el listado, a una persona o a una sucursal. */
    if ($accion === 'entregar') {
        try {
            $mensaje = entregarAnexoDesdeCatalogo(
                $pdo,
                (int)($_POST['id'] ?? 0),
                preg_replace('/\D/', '', (string)($_POST['rut'] ?? '')),
                textoAnexo($_POST['sucursal'] ?? '', 150),
                textoAnexo($_POST['puesto'] ?? '', 190),
                textoAnexo($_POST['mac'] ?? '', 40)
            );
        } catch (Throwable $e) {
            $mensaje = 'No se pudo asignar: ' . $e->getMessage();
            $tipoMensaje = 'bad';
            /* Al volver se abre el mismo anexo, con el error dentro del panel y con
               lo que se había elegido y escrito, para corregir y volver a apretar. */
            $abrirAnexo = (int)($_POST['id'] ?? 0);
            $abrirCon = array_filter([
                'a_rut' => preg_replace('/\D/', '', (string)($_POST['rut'] ?? '')),
                'a_suc' => textoAnexo($_POST['sucursal'] ?? '', 150),
                'a_mac' => textoAnexo($_POST['mac'] ?? '', 40),
            ], fn($v) => $v !== '');
        }
    }

    if ($accion === 'eliminar') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            $st = $pdo->prepare("SELECT anexo FROM anexos_maestro WHERE id = ?");
            $st->execute([$id]);
            $numBorrado = numeroAnexo($st->fetchColumn());

            $quien = $numBorrado !== '' ? quienTieneElAnexo($pdo, $numBorrado) : '';
            if ($quien !== '') {
                throw new RuntimeException('No se puede sacar del catálogo: el anexo '
                    . $numBorrado . ' lo tiene ' . $quien . '. Primero quítaselo en su ficha.');
            }

            $pdo->prepare("DELETE FROM anexos_maestro WHERE id = ?")->execute([$id]);
            $mensaje = 'Anexo ' . $numBorrado . ' sacado del catálogo.';
        } catch (Throwable $e) {
            $mensaje = $e->getMessage();
            $tipoMensaje = 'bad';
        }
    }

    /* Se vuelve por GET para que al recargar no se repita el guardado. La
       revisión de la planilla no: se queda en la página mostrando qué cambiaría. */
    if ($vistaPrevia === null) {
        /* Con los mismos filtros que tenía la lista: si estaba entregando libres,
           sigue viendo los libres. */
        $volver = [];
        parse_str((string)($_POST['volver'] ?? ''), $volver);
        $volver = array_filter(array_intersect_key($volver, array_flip(['q', 'estado', 'sucursal'])), 'is_string');
        header('Location: anexos.php?' . http_build_query($volver + ['msg' => $mensaje, 'tipo' => $tipoMensaje] + ($abrirAnexo ? ['abrir' => $abrirAnexo] + $abrirCon : [])));
        exit;
    }
}

if (isset($_GET['msg']) && trim((string)$_GET['msg']) !== '') {
    $mensaje = (string)$_GET['msg'];
    $tipoMensaje = ($_GET['tipo'] ?? 'ok') === 'bad' ? 'bad' : 'ok';
}

/* "Enlazar con Usuarios": qué se pondría en la ficha de cada persona. Solo se
   muestra; se guarda recién al apretar Aplicar. */
$enlace = null;
if ($puedeEditar && isset($_GET['enlazar'])) {
    try {
        $enlace = planEnlaceAnexos($pdo);
    } catch (Throwable $e) {
        $mensaje = 'No se pudo revisar el enlace: ' . $e->getMessage();
        $tipoMensaje = 'bad';
    }
}

/* =========================================================
   LO QUE SE MUESTRA
   ========================================================= */
$q        = trim((string)($_GET['q'] ?? ''));
$fEstado  = trim((string)($_GET['estado'] ?? ''));
$fSuc     = trim((string)($_GET['sucursal'] ?? ''));
/* Los filtros puestos, para volver a ellos después de guardar o entregar. */
$volverQuery = http_build_query(array_filter(['q' => $q, 'estado' => $fEstado, 'sucursal' => $fSuc], fn($v) => $v !== ''));

$duenos = duenosDeAnexos($pdo);

try {
    $todos = $pdo->query("
        SELECT * FROM anexos_maestro
        ORDER BY CAST(TRIM(COALESCE(anexo,'')) AS UNSIGNED) ASC, id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $todos = [];
}

/* =========================================================
   EN QUE ESTADO ESTA CADA ANEXO

   Dos estados y nada mas, porque la pregunta es una: se puede entregar o no.
   La regla es la que ya usa todo el sistema —estadoAnexoParaMostrar() en
   anexos_estado.php, que comparten usuarios.php y el mapa—:

     ocupado   lo tiene alguien en usuarios, O el catalogo dice a quien esta
               entregado, O el catalogo lo marca OCUPADO.
     libre     ninguna de las tres. Se entrega.

   De los ocupados se anotan aparte dos cosas que sirven para ordenar el
   catalogo, pero que NO son otro estado —el anexo esta ocupado igual—:

     sin_dueno  ocupado pero sin decir de quien. La MAC del aparato dice si hay
                un telefono instalado.
     no_calza   el catalogo y el maestro de usuarios se contradicen, o el mismo
                anexo aparece en dos personas.
   ========================================================= */
/*
   Compartidos: los usan varias personas o son de un puesto (recepciones,
   asistentes de una sucursal). Que los tengan varios en Usuarios es lo normal,
   así que no se avisa como error.

   Quién lo tiene: lo que dice el catálogo, que viene de la planilla de anexos
   (la más precisa); si el catálogo no dice nada, la persona de Usuarios. Las
   personas se reconocen en el maestro de usuarios por su correo.
*/
/*
   A qué está enlazado: el anexo de una persona, a su ficha de Usuarios; un
   compartido (una recepción), a su sucursal. $sucursales son las del sistema.
*/
function armarFilasAnexos(array $todos, array $duenos, array $porCorreo = [], array $sucursales = []): array {
    $filas = [];
    foreach ($todos as $a) {
        $num = numeroAnexo($a['anexo'] ?? '');
        $deEllos = $duenos[$num] ?? [];
        $quien   = $deEllos ? trim((string)$deEllos[0]['nombre']) : '';
        $enMaestro = trim((string)($a['nombre_excel'] ?? ''));
        $estadoCat = strtoupper(trim((string)($a['estado_excel'] ?? '')));
        $compartido = (int)($a['compartido'] ?? 0) === 1;
        $nombresCat = $enMaestro !== '' ? array_values(array_filter(array_map('trim', explode(' / ', $enMaestro)))) : [];
        $correosCat = array_values(array_filter(array_map('trim', preg_split('#\s*/\s*#', mb_strtolower((string)($a['correos'] ?? ''), 'UTF-8')))));
        $conocidas = [];
        foreach ($correosCat as $c) if (isset($porCorreo[$c])) $conocidas[] = $porCorreo[$c];
        /* Si la persona que Usuarios dice que lo tiene está en la lista del catálogo. */
        $enLaLista = function (array $u) use ($correosCat, $nombresCat): bool {
            $c = mb_strtolower(trim((string)($u['correo'] ?? '')), 'UTF-8');
            if ($c !== '' && in_array($c, $correosCat, true)) return true;
            $k = claveNombreAnexo((string)($u['nombre'] ?? ''));
            foreach ($nombresCat as $n) if (claveNombreAnexo($n) === $k) return true;
            return false;
        };

        /* La regla del sistema, la misma de usuarios.php y del mapa: está ocupado
           si lo tiene alguien, si el catálogo dice a quién, o si el catálogo lo
           marca OCUPADO. Lo demás está libre. */
        $ocupado = ($quien !== '' || $enMaestro !== '' || $estadoCat === 'OCUPADO');
        $estado  = $ocupado ? 'ocupado' : 'libre';

        /* Dos cosas que conviene poder buscar, pero que NO son otro estado: el
           anexo está ocupado igual. */
        $sinDueno = $ocupado && $quien === '' && $enMaestro === '';
        $noCalza  = '';
        $aviso    = '';

        if ($compartido) {
            /* Compartido: que lo tengan varios en Usuarios es lo normal. */
            $aviso = count($nombresCat) > 1
                ? 'Compartido: lo usan ' . count($nombresCat) . ' personas.'
                : 'Compartido: lo usa quien esté en ' . ($nombresCat[0] ?? 'ese puesto') . '.';
        } elseif (count($deEllos) > 1) {
            /* Un anexo de una sola persona: si hay dos, alguien quedó mal. */
            $otros = array_map(fn($x) => trim((string)$x['nombre']), array_slice($deEllos, 1));
            $noCalza = 'dos personas';
            $aviso  = 'Lo tienen ' . $quien . ' y ' . implode(', ', $otros)
                    . '. Un anexo es de una sola persona.';
        } elseif ($quien !== '' && $estadoCat === 'LIBRE') {
            $noCalza = 'catalogo';
            $aviso  = 'El catálogo lo da por libre, pero lo tiene ' . $quien . '.';
        } elseif ($quien !== '' && $nombresCat && !$enLaLista($deEllos[0])) {
            /* El catálogo dice una persona y Usuarios otra. */
            $noCalza = 'otra persona';
            $aviso  = 'En Usuarios lo tiene ' . $quien . ', pero el catálogo dice ' . $enMaestro . '.';
        } elseif ($sinDueno) {
            $aviso = 'El catálogo lo da por ocupado pero no dice de quién. La MAC del aparato dice si hay un teléfono instalado.';
        }

        /* Quién lo tiene, en una sola columna: lo que dice el catálogo, y si no
           dice nada, la persona de Usuarios. */
        $tieneTexto = $enMaestro !== '' ? $enMaestro : $quien;

        /* Un compartido de varias personas se nombra por su puesto ("Asistentes
           Antofagasta") o, si la planilla no lo dice, como la recepción de su
           sucursal. Quiénes lo usan queda en el título de la celda. */
        $sucOficial = sucursalDelAnexo((string)($a['sucursal'] ?? ''), $sucursales);
        $rotulo = $tieneTexto;
        $nPersonas = 0;
        if ($compartido && count($nombresCat) > 1) {
            $puesto = '';
            foreach ($nombresCat as $n) if (pareceNombreDePuestoAnexo($n)) { $puesto = $n; break; }
            $nPersonas = count($nombresCat) - ($puesto !== '' ? 1 : 0);
            $rotulo = $puesto !== '' ? $puesto
                    : trim('Recepción ' . ($sucOficial !== '' ? $sucOficial : trim((string)($a['sucursal'] ?? ''))));
        }

        /* A qué está enlazado. El de una persona tiene que estar en su ficha de
           Usuarios; el compartido no es de nadie en particular: va a su sucursal. */
        $enlace = '';
        $enlaceCon = '';
        $enlaceDice = '';
        if (!$ocupado) {
            /* Libre: no hay nada que enlazar. */
        } elseif ($compartido) {
            if ($sucOficial !== '') {
                $enlace = 'sucursal';
                $enlaceCon = $sucOficial;
                $enlaceDice = 'Compartido: va enlazado a la sucursal ' . $sucOficial . ', no a las personas que lo usan.';
            } else {
                $enlace = 'sin_sucursal';
                $sucPorNombre = sucursalDelAnexo($enMaestro, $sucursales);
                if ($sucPorNombre !== '') $enlaceCon = 'por el nombre, ' . $sucPorNombre;
                $enlaceDice = 'Un compartido va enlazado a su sucursal'
                    . (trim((string)($a['sucursal'] ?? '')) !== ''
                        ? ', y «' . trim((string)$a['sucursal']) . '» no es una de las sucursales del sistema.'
                        : ', y este no dice cuál es.')
                    . ' Elígela en el maestro del anexo.';
            }
        } elseif ($deEllos) {
            $enlaceCon = $quien;
            if ($noCalza !== '') {
                $enlace = 'no_calza';
                $enlaceDice = $aviso;
            } else {
                $enlace = 'usuario';
                $enlaceDice = 'Enlazado a la ficha de ' . $quien . ' en Usuarios.';
            }
        } elseif ($enMaestro !== '') {
            $enlace = 'falta';
            $enlaceDice = 'La planilla dice ' . $enMaestro . ', pero no está en ninguna ficha activa de Usuarios.'
                        . ' Usa «Enlazar con Usuarios» o entrégaselo en su ficha.';
        } else {
            $enlace = 'sin_persona';
            $enlaceDice = 'Ocupado, pero no dice de quién: no hay a quién enlazarlo.';
        }
        /* Es una persona si se la reconoce en el maestro de usuarios, o si el nombre
           no es de un puesto ("Silvana Sanchez" aunque todavía no tenga ficha). */
        $esPersona = (bool)$conocidas || ($quien !== '' && ($enMaestro === '' || $enLaLista($deEllos[0])))
                     || ($enMaestro !== '' && !$compartido && !pareceNombreDePuestoAnexo($enMaestro));
        $ref = $conocidas[0] ?? ($deEllos[0] ?? null);

        /* Lo que se ve en "Asignado a": la persona (la de su ficha de Usuarios si
           está enlazada; si no, el nombre de la planilla) o, si lo usan varios,
           solo la sucursal donde está. */
        $asignado = '';
        $asignadoTipo = '';
        if ($ocupado) {
            if ($compartido) {
                $sucCat = trim((string)($a['sucursal'] ?? ''));
                $asignado = $sucOficial !== '' ? $sucOficial
                          : ($sucCat !== '' ? mb_convert_case(mb_strtolower($sucCat, 'UTF-8'), MB_CASE_TITLE, 'UTF-8') : $rotulo);
                $asignadoTipo = 'sucursal';
            } elseif ($quien !== '') {
                $asignado = $quien;
                $asignadoTipo = 'persona';
            } elseif ($enMaestro !== '') {
                $asignado = $enMaestro;
                $asignadoTipo = 'sin_ficha';
            } else {
                $asignadoTipo = 'sin_dato';
            }
        }

        $filas[] = [
            'id'          => (int)($a['id'] ?? 0),
            'anexo'       => $num !== '' ? $num : trim((string)($a['anexo'] ?? '')),
            'estado'      => $estado,
            'entregado'   => $ocupado,
            'sin_dueno'   => $sinDueno,
            'no_calza'    => $noCalza,
            'quien'       => $tieneTexto,
            'es_persona'  => $esPersona,
            'correo'      => $ref ? trim((string)$ref['correo']) : '',
            'area'        => $ref ? trim((string)$ref['area']) : '',
            'suc_persona' => $ref ? trim((string)$ref['sucursal']) : '',
            'numero'      => trim((string)($a['numero'] ?? '')),
            'compartido'  => $compartido,
            'personas'    => $nombresCat,
            'sucursal'    => trim((string)($a['sucursal'] ?? '')),
            /* La sucursal pareja: "IQUIQUE", "Iquique" y "CD VALLE GRANDE" se ven como
               la del sistema (Iquique, Valle Grande). La que no es del sistema, tal cual. */
            'sucursal_ver' => $sucOficial !== '' ? $sucOficial : trim((string)($a['sucursal'] ?? '')),
            'sucursal_sel' => $sucOficial !== '' ? mb_strtoupper($sucOficial, 'UTF-8') : trim((string)($a['sucursal'] ?? '')),
            'mac'         => trim((string)($a['mac'] ?? '')),
            'observacion' => trim((string)($a['observacion'] ?? '')),
            'nombre_cat'  => $enMaestro,
            'estado_cat'  => $estadoCat,
            'aviso'       => $aviso,
            'rotulo'      => $rotulo,
            'n_personas'  => $nPersonas,
            'enlace'      => $enlace,
            'enlace_con'  => $enlaceCon,
            'enlace_dice' => $enlaceDice,
            'asignado'    => $asignado,
            'asignado_tipo' => $asignadoTipo,
        ];
    }
    return $filas;
}

/* Si está disponible, en una palabra, para la pastilla y para el Excel. */
function nombreEstadoAnexo(string $estado): string {
    return $estado === 'libre' ? 'Sí' : 'No';
}

/* Las personas activas por su correo, para reconocer a las de la planilla. */
$porCorreo = [];
try {
    foreach ($pdo->query("SELECT TRIM(nombre) nombre, TRIM(COALESCE(area, '')) area, TRIM(COALESCE(sucursal, '')) sucursal,
                                 LOWER(TRIM(correo)) correo
                            FROM usuarios WHERE TRIM(COALESCE(correo, '')) <> ''
                             AND (bloqueado IS NULL OR TRIM(bloqueado) = '' OR LOWER(TRIM(bloqueado)) IN ('no', '0', 'activo'))") as $u) {
        $porCorreo[$u['correo']] = $u;
    }
} catch (Throwable $e) {
    $porCorreo = [];
}
$sucursalesOficiales = sucursalesOficialesAnexos($pdo);

/* Para entregar un libre: las personas activas, con el anexo que ya tienen. */
$personasEntregar = [];
if ($puedeEditar) {
    try {
        foreach ($pdo->query("SELECT rut, TRIM(nombre) nombre, TRIM(COALESCE(cargo, '')) cargo, TRIM(COALESCE(area, '')) area,
                                     TRIM(COALESCE(sucursal, '')) sucursal, TRIM(COALESCE(anexo, '')) anexo
                                FROM usuarios WHERE TRIM(COALESCE(nombre, '')) <> ''
                                 AND (bloqueado IS NULL OR TRIM(bloqueado) = '' OR LOWER(TRIM(bloqueado)) IN ('no', '0', 'activo'))
                               ORDER BY nombre") as $u) {
            $personasEntregar[] = [
                'rut'     => (string)$u['rut'],
                'nombre'  => $u['nombre'],
                'detalle' => implode(' · ', array_filter([$u['cargo'], $u['area'], $u['sucursal']], fn($x) => $x !== '')),
                'anexo'   => numeroAnexo($u['anexo']),
            ];
        }
    } catch (Throwable $e) {
        $personasEntregar = [];
    }
}
$filasTodas = armarFilasAnexos($todos, $duenos, $porCorreo, $sucursalesOficiales);

/* Los filtros se aplican sobre las filas ya armadas, así el de "ocupado" mira
   el cruce con usuarios y no la columna del catálogo, que puede estar atrasada. */
function filtrarAnexos(array $filas, string $q, string $estado, string $suc): array {
    $qn = mb_strtolower(trim($q), 'UTF-8');
    return array_values(array_filter($filas, function ($f) use ($qn, $estado, $suc) {
        if ($estado === 'libres'    && $f['estado'] !== 'libre') return false;
        /* Disponibles sin nada: ni persona, ni sucursal, ni teléfono (MAC). */
        if ($estado === 'vacios' && !($f['estado'] === 'libre' && $f['sucursal_ver'] === '' && $f['mac'] === '')) return false;
        if ($estado === 'ocupados'  && !$f['entregado']) return false;
        /* Estos dos no son estados: son cortes dentro de los ocupados, para poder
           salir a ordenar el catálogo. */
        if ($estado === 'sin_dueno' && !$f['sin_dueno']) return false;
        if ($estado === 'no_calza'  && $f['no_calza'] === '') return false;
        if ($estado === 'compartidos' && !$f['compartido']) return false;
        if ($estado === 'sin_enlazar' && !in_array($f['enlace'], ['falta', 'no_calza', 'sin_sucursal'], true)) return false;

        if ($suc !== '' && mb_strtolower($f['sucursal_ver'], 'UTF-8') !== mb_strtolower($suc, 'UTF-8')) return false;

        if ($qn !== '') {
            $heno = mb_strtolower(implode(' ', [
                $f['anexo'], $f['numero'], $f['quien'], $f['correo'], $f['area'],
                $f['sucursal'], $f['sucursal_ver'], $f['suc_persona'], $f['mac'], $f['observacion'], $f['nombre_cat'],
            ]), 'UTF-8');
            if (strpos($heno, $qn) === false) return false;
        }
        return true;
    }));
}

$filas = filtrarAnexos($filasTodas, $q, $fEstado, $fSuc);

/* Las sucursales del catálogo, para el desplegable. */
/* Primero las del sistema, en su orden de norte a sur; después las que el
   catálogo trae y no son del sistema (tal cual, para no perderlas). */
$sucursalesAnexo = [];
$sucursalesFuera = [];
foreach ($filasTodas as $f) {
    if ($f['sucursal_ver'] === '') continue;
    if (sucursalDelAnexo($f['sucursal_ver'], $sucursalesOficiales) === '') $sucursalesFuera[$f['sucursal_ver']] = true;
}
$sucursalesFuera = array_keys($sucursalesFuera);
sort($sucursalesFuera, SORT_NATURAL | SORT_FLAG_CASE);
foreach ($sucursalesOficiales as $s) {
    foreach ($filasTodas as $f) if ($f['sucursal_ver'] === $s) { $sucursalesAnexo[] = $s; break; }
}
$sucursalesAnexo = array_merge($sucursalesAnexo, $sucursalesFuera);

$nTotal    = count($filasTodas);
$nLibres   = count(array_filter($filasTodas, fn($f) => $f['estado'] === 'libre'));
$nOcupados = $nTotal - $nLibres;
/* Dentro de los ocupados: los que no dicen de quién, y los que tienen el
   catálogo y el maestro de usuarios diciendo cosas distintas. */
$nSinDueno = count(array_filter($filasTodas, fn($f) => $f['sin_dueno']));
$nNoCalza  = count(array_filter($filasTodas, fn($f) => $f['no_calza'] !== ''));
$nCompartidos = count(array_filter($filasTodas, fn($f) => $f['compartido']));
/* Ocupados que todavía no están enlazados a su persona o a su sucursal. */
$nSinEnlazar = count(array_filter($filasTodas, fn($f) => in_array($f['enlace'], ['falta', 'no_calza', 'sin_sucursal'], true)));
/* De los libres, los que tienen un teléfono instalado (el catálogo trae su MAC):
   esos se entregan sin tener que instalar nada. */
$nLibresConTel = count(array_filter($filasTodas, fn($f) => $f['estado'] === 'libre' && $f['mac'] !== ''));
/* Y los que no tienen nada: ni persona, ni sucursal, ni teléfono. */
$nVacios = count(array_filter($filasTodas, fn($f) => $f['estado'] === 'libre' && $f['sucursal_ver'] === '' && $f['mac'] === ''));
/* Las MAC que están en más de un anexo: una de las dos está mal, y al asignar
   se avisa para revisar la etiqueta del teléfono. */
$anexosPorMac = [];
foreach ($filasTodas as $fm) {
    $km = macClaveAnexos($fm['mac']);
    if ($km !== '') $anexosPorMac[$km][] = $fm['anexo'];
}

/* =========================================================
   EXPORTAR A EXCEL
   Se lleva lo que está a la vista: los mismos filtros del listado, para que la
   planilla y la pantalla digan lo mismo.
   ========================================================= */
if (isset($_GET['exportar_excel'])) {
    bloquearSiNoAdmin();

    $nombreArchivo = 'anexos_' . date('Y-m-d_H-i') . '.xls';
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $nombreArchivo . '"');
    header('Cache-Control: max-age=0');

    $columnas = [
        'Anexo'                 => fn($f) => $f['anexo'],
        'Número'                => fn($f) => $f['numero'],
        'Disponible'            => fn($f) => nombreEstadoAnexo($f['estado']),
        'Asignado a'            => fn($f) => $f['asignado'],
        'Lo usan'               => fn($f) => $f['asignado_tipo'] === 'sucursal' ? implode(', ', $f['personas']) : '',
        'Correo'                => fn($f) => $f['asignado_tipo'] === 'sucursal' ? '' : $f['correo'],
        'Sucursal'              => fn($f) => $f['sucursal_ver'],
        'MAC del teléfono'      => fn($f) => $f['mac'],
        'Observación'           => fn($f) => $f['observacion'],
    ];

    $filtroDicho = [];
    if ($q !== '')       $filtroDicho[] = 'búsqueda "' . $q . '"';
    if ($fEstado !== '') $filtroDicho[] = 'estado: ' . $fEstado;
    if ($fSuc !== '')    $filtroDicho[] = 'sucursal: ' . $fSuc;

    echo "\xEF\xBB\xBF";
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8">';
    echo '<style>
        table{border-collapse:collapse;font-family:Arial,Helvetica,sans-serif;font-size:12px;}
        th{background:#111;color:#ffc107;font-weight:900;text-transform:uppercase;border:1px solid #555;padding:7px;}
        td{border:1px solid #ccc;padding:6px;mso-number-format:"\@";}
        .title{font-size:18px;font-weight:900;margin-bottom:6px;}
        .meta{font-size:12px;margin-bottom:12px;color:#444;}
    </style></head><body>';
    echo '<div class="title">Anexos telefónicos</div>';
    echo '<div class="meta">Exportado: ' . h(date('d-m-Y H:i'))
       . ' · ' . count($filas) . ' anexo(s) en esta planilla'
       . ($filtroDicho ? ' · Filtros: ' . h(implode(' · ', $filtroDicho)) : '')
       . '<br>Del catálogo completo (' . $nTotal . '): ' . $nLibres . ' disponibles y '
       . $nOcupados . ' asignados'
       . '.'
       . '</div>';

    echo '<table><thead><tr>';
    foreach (array_keys($columnas) as $titulo) echo '<th>' . h($titulo) . '</th>';
    echo '</tr></thead><tbody>';
    foreach ($filas as $f) {
        echo '<tr>';
        foreach ($columnas as $def) echo '<td>' . h($def($f)) . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table></body></html>';
    exit;
}

/* La URL con los filtros puestos, para que el botón de Excel se lleve lo mismo
   que está a la vista. */
$urlExcel = 'anexos.php?exportar_excel=1'
          . ($q !== '' ? '&q=' . urlencode($q) : '')
          . ($fEstado !== '' ? '&estado=' . urlencode($fEstado) : '')
          . ($fSuc !== '' ? '&sucursal=' . urlencode($fSuc) : '');
?><!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Anexos - Soporte IT</title>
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
        .filters{display:grid;grid-template-columns:minmax(260px,1fr) auto;gap:10px;align-items:end}
        label{display:block;font-size:10px;font-weight:900;text-transform:uppercase;color:#555;margin-bottom:7px}
        .form-control{width:100%;height:42px;border:1px solid #d1d5db;border-radius:8px;padding:0 12px;font-weight:800;background:#fff;color:#111;outline:none}
        textarea.form-control{height:86px;padding:11px 12px;resize:vertical}
        .form-control:focus{border-color:var(--yellow);box-shadow:0 0 0 3px rgba(255,193,7,.14)}
        .btn{height:38px;border:0;border-radius:8px;padding:0 13px;font-weight:900;text-transform:uppercase;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:7px;font-size:11px;white-space:nowrap}
        .btn.icon-btn{width:34px;height:32px;padding:0;border-radius:7px}
        .btn.yellow{background:var(--yellow);color:#111}.btn.dark{background:#111;color:#fff}.btn.red{background:var(--red);color:#fff}.btn.gray{background:#e5e7eb;color:#111}
        .table-wrap{overflow-x:auto;overflow-y:visible}
        table{width:100%;border-collapse:collapse;min-width:760px}
        th,td{padding:13px 14px;border-bottom:1px solid #eee;text-align:left;vertical-align:middle;font-size:13px}
        th{background:#fafafa;color:#555;text-transform:uppercase;font-size:10px;font-weight:900;letter-spacing:.35px}
        td{font-weight:800;color:#222}
        tr:hover td{background:#fffdf5}
        .mono{font-family:Consolas,monospace;font-weight:900}
        .muted{color:#777;font-weight:700}
        .actions-col{width:58px;text-align:center}
        .actions-cell{text-align:center}
        .empty{padding:42px 28px;text-align:center;color:#666;font-weight:900}
        .modal-backdrop{position:fixed;inset:0;background:rgba(0,0,0,.58);z-index:3000;display:none;align-items:center;justify-content:center;padding:24px}
        .modal-backdrop.open{display:flex}
        .modal{width:min(640px,100%);max-height:92vh;overflow:auto;background:#fff;border-radius:8px;box-shadow:0 24px 70px rgba(0,0,0,.35)}
        .modal-head{height:58px;background:#111;color:#fff;border-top:5px solid var(--yellow);display:flex;align-items:center;justify-content:space-between;padding:0 18px}
        .modal-head h3{margin:0;font-size:16px;text-transform:uppercase;font-weight:900;display:flex;gap:9px;align-items:center}
        .modal-body{padding:18px}
        .form-grid{display:grid;grid-template-columns:1fr;gap:14px}
        .form-actions{display:flex;align-items:center;justify-content:flex-end;gap:10px;margin-top:16px}
        .form-actions .delete-btn{margin-right:auto}
        body.solo-lectura .admin-only{display:none!important}
        @media(max-width:700px){.content{padding:16px}.maestro-head{align-items:flex-start;flex-direction:column}.filters{grid-template-columns:1fr}.btn{width:100%}}


/* =========================================================
   DOS COLUMNAS: MAESTRO FIJO Y LISTADO
   El mismo diseño de usuarios, equipos, impresoras y remotos: el maestro a la
   izquierda y el listado a la derecha, las dos cajas partiendo a la misma
   altura y cada una con su propio scroll.
   ========================================================= */
.content { height: 100vh !important; overflow: hidden !important; padding: 16px !important; }
.page-dos-columnas {
    display: flex;
    gap: 16px;
    align-items: stretch;
    height: calc(100vh - 32px);
    min-height: 0;
}
.page-dos-columnas .form-column {
    flex: 0 0 340px;
    width: 340px;
    max-width: 340px;
    min-height: 0;
    overflow: hidden;
}
.page-dos-columnas .table-column {
    flex: 1 1 auto;
    min-width: 0;
    min-height: 0;
    overflow: hidden;
}
.page-dos-columnas .maestro {
    display: flex;
    flex-direction: column;
    height: 100%;
    min-height: 0;
    overflow: hidden;
}
.page-dos-columnas .maestro-head,
.page-dos-columnas .toolbar { flex: 0 0 auto; }
.page-dos-columnas .table-wrap {
    flex: 1 1 auto;
    min-height: 0;
    overflow-y: auto;
    overflow-x: auto;
    scrollbar-gutter: stable;
}

/* El formulario se desplaza dentro y los botones quedan pegados abajo. */
.cuerpo-maestro {
    flex: 1 1 auto;
    min-height: 0;
    overflow-y: auto;
    padding: 16px 16px 0;
    display: flex;
    flex-direction: column;
}
.cuerpo-maestro .form-grid { flex: 0 0 auto; gap: 11px; }
.cuerpo-maestro .form-control { height: 38px; }
.cuerpo-maestro textarea.form-control { height: 70px; }
/* Los tres botones en una línea. Ojo: acá no se toca el display, que Eliminar
   se muestra y se esconde por estilo en línea desde el JS. */
.cuerpo-maestro .form-actions {
    position: sticky;
    bottom: 0;
    background: #fff;
    display: flex;
    flex-wrap: nowrap;
    align-items: center;
    justify-content: flex-start;
    gap: 7px;
    margin-top: 14px;
    padding: 10px 0 14px;
    border-top: 1px solid var(--line);
}
.cuerpo-maestro .form-actions .btn {
    flex: 1 1 0;
    min-width: 0;
    height: 40px;
    padding: 0 6px;
    font-size: 11px;
    white-space: nowrap;
    overflow: hidden;
}
.cuerpo-maestro .form-actions .delete-btn { margin-right: 0; }


/* =========================================================
   LA GRILLA
   Un dato por celda, una línea por celda, filas del alto de una línea.
   ========================================================= */
#chipsTable { table-layout: fixed; min-width: 720px; font-size: 12px; }
/* Cabecera fija: va pegada en el thead completo, que es donde el sticky toma. */
#chipsTable thead { position: sticky; top: 0; z-index: 6; }
#chipsTable thead th {
    background: #111;
    color: #fff;
    height: 30px;
    padding: 4px 8px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .3px;
    text-align: left;
    border: 1px solid #2b2b2b;
    border-bottom: 2px solid var(--yellow);
    white-space: nowrap;
}
#chipsTable tbody tr { background: #fff; }
#chipsTable tbody tr:nth-child(even) { background: #fafbfc; }
#chipsTable tbody tr:hover td { background: #fff8e1; }
body.modo-admin #chipsTable tbody tr { cursor: pointer; }
#chipsTable tbody td {
    height: 26px;
    padding: 3px 8px;
    border: 1px solid #e9edf2;
    vertical-align: middle;
    font-size: 12px;
    font-weight: 700;
    color: #111;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    line-height: 1.2;
}
#chipsTable tbody td b { font-weight: 900; font-size: 12px; }
#chipsTable .mono { font-family: Consolas, monospace; font-weight: 800; font-size: 11px; }
#chipsTable .vacio { color: #c4cad1; font-weight: 700; }

#chipsTable thead th.col-num { width: 40px; }
#chipsTable thead th.col-pcs { width: 130px; }
#chipsTable thead th.col-sim { width: 200px; }
/* Solo el cuerpo: en la cabecera el "#" queda blanco como los otros rótulos. */
#chipsTable tbody .col-num {
    text-align: right;
    color: #9aa3ad;
    font-weight: 700;
    background: #f4f6f8;
}
#chipsTable tbody tr:hover .col-num { background: #f3e7c0; }

/* La fila que se está editando queda marcada. */
#chipsTable tbody tr.fila-en-maestro td {
    background: #fff8e1;
    box-shadow: inset 0 0 0 1px var(--yellow);
}

@media (max-width: 1200px) {
    .page-dos-columnas .form-column { flex: 0 0 300px; width: 300px; max-width: 300px; }
}

/* =========================================================
   LA FICHA DEL CHIP
   Lo mismo que en usuarios, equipos, impresoras y remotos: el maestro fijo de la
   izquierda ya no se muestra y al apretar una fila entra este panel por la
   derecha. El formulario sigue en la página, escondido, porque de ahí sale el
   borrado.
   ========================================================= */
.page-dos-columnas .form-column { display: none !important; }
.page-dos-columnas .table-column { flex: 1 1 auto !important; width: 100% !important; max-width: none !important; }

/* En anexos el maestro entra por la derecha al apretar una fila o "Nuevo
   anexo", y se cierra con su botón o con Esc. */
.page-dos-columnas .form-column.abierta {
    display: block !important;
    position: fixed; top: 0; right: 0; bottom: 0;
    width: 400px; max-width: 100vw;
    z-index: 1200; background: #fff;
    box-shadow: -18px 0 40px rgba(0,0,0,.22);
}
.page-dos-columnas .form-column.abierta .maestro { height: 100%; border-radius: 0; }

/* Entregar un libre: lo primero del panel. */
.anx-entregar{margin:0 0 14px;padding:12px;background:#fffdf3;border:1px solid #f0d68a;border-left:3px solid var(--yellow, #ffc107);border-radius:8px;display:flex;flex-direction:column;gap:8px}
.anx-entregar[hidden]{display:none}
.anx-entregar .rotulo{font-size:11px;font-weight:900;text-transform:uppercase;letter-spacing:.4px;color:#7a5a00}
.anx-entregar small.ayuda{font-size:11px;color:#6b5a1e;font-weight:700}
.anx-entregar-opciones{max-height:320px;overflow-y:auto;display:flex;flex-direction:column;gap:2px}
.anx-entregar-opciones button{display:flex;flex-direction:column;align-items:flex-start;gap:1px;text-align:left;border:1px solid transparent;background:#fff;border-radius:6px;padding:6px 9px;cursor:pointer;font-family:inherit}
.anx-entregar-opciones button b{font-size:12.5px;color:#111}
.anx-entregar-opciones button small{font-size:10.5px;color:#6b7280;font-weight:700}
.anx-entregar-opciones button:hover, .anx-entregar-opciones button.marcado{background:#ffc107;border-color:#ffc107}
.anx-entregar-opciones button:hover small, .anx-entregar-opciones button.marcado small{color:#3b2f00}
.anx-entregar-grupo{font-size:9.5px;font-weight:900;text-transform:uppercase;letter-spacing:.4px;color:#8a949e;padding:6px 4px 2px}
.anx-entregar-nada{font-size:11.5px;color:#8a949e;font-weight:700;padding:4px}

/* El botón de cada libre en el listado. */
.btn-entregar-fila{height:20px;border:1px solid #f0d68a;border-radius:999px;background:#fffdf3;color:#7a5a00;font-family:inherit;font-size:9.5px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;padding:0 12px;cursor:pointer;line-height:1}
.btn-entregar-fila:hover{background:#ffc107;color:#111;border-color:#ffc107}

/* "Asignado a": un ícono de persona o de edificio (sucursal) antes del nombre. */
#anexosTable .asig-icono{width:14px;text-align:center;color:#9aa3ad;font-size:11px;margin-right:7px}

/* El panel de asignar: solo número, a quién y MAC; el formulario del anexo se esconde. */
#formAnexo.modo-asignar .form-grid, #formAnexo.modo-asignar .anexo-quien-tiene, #formAnexo.modo-asignar .form-actions{display:none !important}
.anx-entregar label{margin:4px 0 -2px}
.anx-datos{display:flex;gap:10px}
.anx-datos > div{flex:1 1 0;background:#fff;border:1px solid #eadfb8;border-radius:8px;padding:7px 10px;display:flex;flex-direction:column;gap:2px;min-width:0}
.anx-datos span{font-size:9.5px;font-weight:900;text-transform:uppercase;letter-spacing:.4px;color:#8a949e}
.anx-datos b{font-size:13px;color:#111;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.anx-elegido{display:flex;align-items:center;gap:10px;background:#fff;border:1px solid #ffc107;border-radius:8px;padding:8px 10px}
.anx-elegido[hidden], #anxBuscador[hidden]{display:none}
.anx-elegido > div{flex:1 1 auto;min-width:0;display:flex;flex-direction:column;gap:1px}
.anx-elegido b{font-size:13.5px;color:#111}
.anx-elegido small{font-size:11px;color:#6b7280;font-weight:700}
.anx-elegido .btn{height:30px;padding:0 12px;font-size:11px}
#anxBuscador{display:flex;flex-direction:column;gap:6px}
.anx-asignar-btn{height:42px;font-size:13px;margin-top:4px}
.anx-asignar-btn:disabled{opacity:.45;cursor:not-allowed}
.anx-link{border:0;background:none;color:#5b6675;font-family:inherit;font-size:11.5px;font-weight:800;text-decoration:underline;cursor:pointer;align-self:center;padding:2px}
.anx-link:hover{color:#111}
.anx-entregar-error{background:#fdecea;border:1px solid #f5c6c2;color:#b42318;border-radius:8px;padding:8px 10px;font-size:12px;font-weight:800}
.anx-entregar-error[hidden], .anx-mac-repetida[hidden]{display:none}
.anx-mac-repetida{margin-top:-4px;font-size:11px;font-weight:800;color:#8a6100;background:#fff4d6;border-radius:6px;padding:5px 8px}

.anexo-titulo-acciones { margin-left: auto; }
.btn-nuevo-anexo {
    height: 34px;
    border: 1px solid #111;
    border-radius: 8px;
    background: #111;
    color: var(--yellow);
    font-family: inherit;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .3px;
    padding: 0 14px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    white-space: nowrap;
}
.btn-nuevo-anexo:hover { background: var(--yellow); color: #111; }
.maestro-head { display: flex; align-items: center; gap: 12px; }

.panel-anexo {
    position: fixed;
    top: 0;
    right: 0;
    bottom: 0;
    width: min(680px, 52vw);
    background: #f3f5f8;
    border-left: 1px solid #d7dde5;
    box-shadow: -18px 0 40px rgba(0,0,0,.18);
    z-index: 1400;
    display: none;
    flex-direction: column;
}
.panel-anexo.abierto { display: flex; }
.panel-anexo-head {
    flex: 0 0 auto;
    background: #111;
    border-bottom: 3px solid var(--yellow);
    padding: 14px 18px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}
.panel-anexo-quien { display: flex; align-items: center; gap: 13px; min-width: 0; }
.panel-anexo-icono {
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
.panel-anexo-head h2 { margin: 0; font-size: 18px; font-weight: 900; color: #fff; line-height: 1.15; }
.panel-anexo-head .sub { display: block; margin-top: 3px; font-size: 11px; font-weight: 800; color: #cbd5e1; }
.anexo-accion-borrar {
    margin-top: 6px;
    background: none;
    border: 0;
    padding: 0;
    font-family: inherit;
    font-size: 11px;
    font-weight: 900;
    color: #ff9b9b;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 6px;
}
.anexo-accion-borrar:hover:not(:disabled) { color: #fff; text-decoration: underline; }
.anexo-accion-borrar:disabled { color: #6b7280; cursor: default; }
.panel-anexo-cerrar { background: none; border: 0; color: #fff; font-size: 30px; line-height: 1; cursor: pointer; padding: 0 4px; }
.panel-anexo-cerrar:hover { color: var(--yellow); }

#formFichaChip { flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column; }
.panel-anexo-cuerpo { flex: 1 1 auto; min-height: 0; overflow-y: auto; padding: 18px; }
.panel-anexo-pie {
    flex: 0 0 auto;
    display: flex;
    gap: 9px;
    padding: 12px 18px;
    border-top: 1px solid var(--line);
    background: #fff;
}
.btn-anexo-guardar,
.btn-anexo-cancelar {
    height: 34px;
    border-radius: 6px;
    padding: 0 16px;
    font-family: inherit;
    font-size: 12.5px;
    font-weight: 800;
    cursor: pointer;
    white-space: nowrap;
}
.btn-anexo-guardar { border: 1px solid #111; background: #111; color: var(--yellow); }
.btn-anexo-guardar:hover { background: var(--yellow); border-color: var(--yellow); color: #111; }
.btn-anexo-cancelar { border: 1px solid #cfd6de; background: #fff; color: #4b5563; }
.btn-anexo-cancelar:hover { background: #f3f5f8; color: #111; }

.anexo-grupo { background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 14px 16px; margin-bottom: 13px; }
.anexo-grupo-titulo {
    margin: 0 0 12px;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .5px;
    color: #111;
    border-left: 4px solid var(--yellow);
    padding-left: 9px;
}
.anexo-datos { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px 18px; }
.anexo-dato { min-width: 0; }
.anexo-dato.ancho { grid-column: 1 / -1; }
.anexo-dato .rotulo {
    display: block;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .4px;
    color: #6b7684;
    margin-bottom: 3px;
}
.anexo-dato input,
.anexo-dato textarea {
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
    box-sizing: border-box;
}
.anexo-dato textarea { height: 78px; padding: 9px 11px; resize: vertical; line-height: 1.35; }
.anexo-dato input:focus,
.anexo-dato textarea:focus { border-color: var(--yellow); box-shadow: 0 0 0 3px rgba(255,193,7,.18); }
.anexo-dato .mono-campo { font-family: Consolas, monospace; }

@media (max-width: 1100px) {
    .panel-anexo { width: 100%; }
    .anexo-datos { grid-template-columns: minmax(0, 1fr); }
}


/* =========================================================
   LA GRILLA, IGUAL QUE LA DE REMOTOS Y USUARIOS

   Cabecera negra pegada arriba, filas de 26px y una sola linea por fila. Con
   200 anexos es la unica forma de ver varios de una pasada; lo que no cabe se
   corta con puntos suspensivos y se lee completo en el titulo de la celda.
   ========================================================= */
#anexosTable {
    width: 100% !important;
    min-width: 1000px !important;
    font-size: 12px !important;
    border-collapse: collapse !important;
}

#anexosTable thead {
    position: sticky !important;
    top: 0 !important;
    z-index: 6 !important;
}
#anexosTable thead th {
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
    border-bottom: 2px solid var(--yellow, #ffc107) !important;
    white-space: nowrap !important;
}

#anexosTable tbody tr { background: #fff !important; }
#anexosTable tbody tr:nth-child(even) { background: #fafbfc !important; }
#anexosTable tbody tr:hover td { background: #fff8e1 !important; }
body.modo-admin #anexosTable tbody tr { cursor: pointer !important; }

#anexosTable tbody td {
    height: 26px !important;
    padding: 3px 8px !important;
    border: 1px solid #e9edf2 !important;
    vertical-align: middle !important;
    font-size: 12px !important;
    font-weight: 700 !important;
    color: #111 !important;
    white-space: nowrap !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
    line-height: 1.2 !important;
    text-align: left !important;
    max-width: 0;          /* sin esto el ellipsis no toma en una tabla */
}
#anexosTable tbody td b { font-weight: 900 !important; font-size: 12px !important; }
#anexosTable .mono { font-family: Consolas, monospace !important; font-weight: 800 !important; font-size: 11px !important; }
#anexosTable .vacio { color: #c4cad1 !important; font-weight: 700 !important; }

/* El numero de fila, apagado y a la derecha, como en remotos. */
#anexosTable thead th.col-num { width: 40px !important; }
#anexosTable tbody .col-num {
    text-align: right !important;
    color: #9aa3ad !important;
    font-weight: 700 !important;
    background: #f4f6f8 !important;
}
#anexosTable tbody tr:hover .col-num { background: #f3e7c0 !important; }

/* La fila que se esta editando queda marcada. */
#anexosTable tbody tr.fila-en-maestro td {
    background: #fff8e1 !important;
    box-shadow: inset 0 0 0 1px var(--yellow, #ffc107);
}

/* Anchos: el anexo y el estado angostos, el resto reparte. */
#anexosTable thead th.col-anexo  { width: 80px !important; }
#anexosTable thead th.col-estado { width: 110px !important; }
#anexosTable thead th.col-mac    { width: 140px !important; }
#anexosTable thead th.col-suc    { width: 130px !important; }
#anexosTable thead th.col-enlace { width: 230px !important; }

/* La pastilla, mas chica para que quepa en los 26px. */
#anexosTable .pastilla-estado {
    padding: 1px 7px !important;
    font-size: 9.5px !important;
    line-height: 1.5 !important;
}

/* Los que estan a nombre de un puesto y no de una persona. */
#anexosTable .es-puesto {
    margin-left: 6px;
    font-size: 9px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .3px;
    color: #7c8a95;
    background: #f1f4f7;
    border-radius: 999px;
    padding: 1px 6px;
}

/* =========================================================
   LO PROPIO DEL MAESTRO DE ANEXOS
   ========================================================= */

/* El estado se ve de un vistazo, sin tener que leer. Verde el que esta libre
   para entregar, gris el que ya tiene dueño. */
.pastilla-estado{
    display:inline-flex;align-items:center;gap:6px;
    padding:3px 10px;border-radius:999px;
    font-size:10.5px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;
    white-space:nowrap;
}
.pastilla-estado.libre{background:#e7f6ec;color:#15803d;border:1px solid #bbe5c8}
.pastilla-estado.ocupado{background:#eef1f4;color:#475569;border:1px solid #d7dee6}

/* Ocupado pero sin decir de quien: la celda no queda vacia, que se leeria
   como si estuviera libre. */
.sin-dueno{
    font-size:9px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;
    color:#8a6100;background:#fff4d6;border-radius:999px;padding:1px 6px;
}

/* Los filtros de arriba del listado: una fila, con su rotulo escrito. */
.filtros-anexo{
    display:flex;flex-wrap:wrap;align-items:flex-end;gap:10px;
}
.filtros-anexo > div{display:flex;flex-direction:column;gap:4px}
.filtros-anexo label{
    font-size:10px;font-weight:900;text-transform:uppercase;letter-spacing:.4px;color:#5b6675;
}
.filtros-anexo .form-control{height:38px;min-width:150px}
.filtros-anexo .busca{min-width:260px;flex:1}

/* El resumen: cuantos hay, cuantos libres, cuantos ocupados. */
.resumen-anexos{
    display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px;
}
.resumen-anexos span{
    font-size:11.5px;font-weight:700;color:#475569;
    background:#fff;border:1px solid var(--line);border-radius:999px;padding:5px 12px;
}
.resumen-anexos b{color:#111;font-weight:900}
/* Los tres que importan van pintados; el resto queda en blanco para que no
   compitan entre ellos. */
.resumen-anexos .fuerte.libre{background:#e7f6ec;border-color:#bbe5c8;color:#15803d}
.resumen-anexos .fuerte.libre b{color:#15803d}
.resumen-anexos .fuerte.duda{background:#fff4d6;border-color:#f0d68a;color:#8a6100}
.resumen-anexos .fuerte.duda b{color:#8a6100}
.resumen-anexos .fuerte.mal{background:#fdecea;border-color:#f5c6c2;color:#b42318}
.resumen-anexos .fuerte.mal b{color:#b42318}

/* La explicación de los estados raros, arriba del listado. */
.nota-anexos{
    margin:0 0 12px;font-size:12px;line-height:1.5;color:#5b6675;
    background:#fffdf3;border:1px solid #ecdfae;border-left:3px solid var(--yellow);
    border-radius:8px;padding:9px 12px;
}
.nota-anexos b{color:#111}

/* De dónde sale el nombre, cuando no es una persona del maestro. */
.de-donde{display:block;font-size:10.5px;color:#7c8a95;font-weight:600;margin-top:2px}

.col-anexo{width:88px}
.col-estado{width:118px}
.col-mac{width:150px}
.col-suc{width:150px}

/* Cuando el maestro dice una cosa y usuarios dice otra, se avisa en la fila. */
.aviso-fila{
    display:block;font-size:10.5px;color:#8a6100;font-weight:700;margin-top:2px;
}

/* La caja que dice quién tiene el anexo. Es de lectura: entregarlo o quitarlo
   se hace en la ficha de la persona, en el maestro de usuarios, y si se pudiera
   hacer en los dos lados terminarían diciendo cosas distintas. */
.anexo-quien-tiene{
    margin:2px 0 0;padding:10px 12px;
    background:#f8fafc;border:1px solid var(--line);border-left:3px solid var(--yellow);
    border-radius:8px;display:flex;flex-direction:column;gap:2px;
}
.anexo-quien-tiene .rotulo{
    font-size:10px;font-weight:900;text-transform:uppercase;letter-spacing:.4px;color:#5b6675;
}
.anexo-quien-tiene b{font-size:13px;color:#111}
.anexo-quien-tiene small{font-size:11px;color:#5b6675}

/* El botón de exportar: verde como en los otros listados, y del mismo alto que
   el botón negro que tiene al lado. */
.btn-excel-anexo{
    flex:0 0 auto;height:36px;
    border:1px solid #b7e0c2;border-radius:8px;
    background:#fff;color:#198754;
    font-family:inherit;font-size:11.5px;font-weight:900;
    text-transform:uppercase;letter-spacing:.3px;
    padding:0 15px;cursor:pointer;text-decoration:none;
    display:inline-flex;align-items:center;gap:8px;
}
.btn-excel-anexo:hover{background:#198754;color:#fff;border-color:#198754}

.vacio{color:#9aa5b1}

/* Compartido: recepciones y puestos que usa cualquiera de ahí. */
#anexosTable .es-compartido, .anx-tabla .es-compartido{
    margin-right:6px;font-size:9px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;
    color:#7a5a00;background:#fff4d6;border-radius:999px;padding:1px 7px;
}
#anexosTable .mas-personas{font-size:10px;font-weight:900;color:#5b6675}
#anexosTable .col-numero{width:110px}
.anexo-compartido-check{display:flex;align-items:flex-start;gap:8px;margin:2px 0 4px;font-size:12px;font-weight:700;color:#333;cursor:pointer;text-transform:none;letter-spacing:0}
.anexo-compartido-check input{width:16px;height:16px;margin-top:1px;accent-color:#ffc107}

/* El botón de subir la planilla, junto al de exportar. */
.btn-planilla-anexo{
    flex:0 0 auto;height:36px;border:1px solid #f0d68a;border-radius:8px;background:#fffdf3;color:#7a5a00;
    font-family:inherit;font-size:11.5px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;
    padding:0 15px;cursor:pointer;display:inline-flex;align-items:center;gap:8px;
}
.btn-planilla-anexo:hover{background:#ffc107;color:#111;border-color:#ffc107}
a.btn-planilla-anexo{text-decoration:none}
.resumen-anexos .fuerte.libre small{font-size:inherit;font-weight:700;opacity:.85}
.resumen-anexos a{color:inherit;text-decoration:none}

/* A qué está enlazado: verde si está en la ficha de su persona o en su sucursal,
   amarillo si falta, rojo si el catálogo y la ficha dicen cosas distintas. */
.enl{display:inline-block;margin-right:6px;font-size:9px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;border-radius:999px;padding:1px 7px;border:1px solid transparent;line-height:1.5}
.enl.usuario, .enl.sucursal{background:#e7f6ec;color:#15803d;border-color:#bbe5c8}
.enl.falta, .enl.sin_sucursal{background:#fff4d6;color:#8a6100;border-color:#f0d68a}
.enl.no_calza{background:#fdecea;color:#b42318;border-color:#f5c6c2}
.enl.sin_persona{background:#f1f4f7;color:#7c8a95;border-color:#e2e8ee}

/* Las ventanas de la planilla. */
.anx-fondo{position:fixed;inset:0;background:rgba(17,17,17,.55);z-index:1300;display:none;align-items:flex-start;justify-content:center;padding:30px 16px;overflow-y:auto}
.anx-fondo.abierto{display:flex}
.anx-ventana{background:#fff;border-radius:14px;width:min(640px,100%);box-shadow:0 22px 60px rgba(0,0,0,.3);display:flex;flex-direction:column;max-height:calc(100vh - 60px)}
.anx-ventana.anx-ancha{width:min(1180px,100%)}
.anx-cab{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:15px 20px;border-bottom:1px solid #e5e7eb}
.anx-cab h3{margin:0;font-size:16px;font-weight:900;color:#111;display:flex;align-items:center;gap:9px}
.anx-cab h3 i{color:#c9a227}
.anx-cerrar{border:0;background:none;font-size:26px;line-height:1;color:#8a949e;cursor:pointer;text-decoration:none}
.anx-cerrar:hover{color:#111}
.anx-cuerpo{padding:16px 20px;overflow-y:auto;font-size:13px;color:#222;line-height:1.5}
.anx-cuerpo p{margin:0 0 10px}
.anx-nota{font-size:12px;color:#5b6675;font-weight:700}
.anx-chips{display:flex;flex-wrap:wrap;gap:8px;margin:4px 0 12px}
.anx-chips span{border:1px solid #e5e7eb;border-radius:999px;padding:4px 12px;font-size:11.5px;font-weight:800;color:#374151;background:#fafbfc}
.anx-chips span.fuerte{background:#fff4d6;border-color:#f0d68a;color:#7a5a00}
.anx-tabla-caja{border:1px solid #e5e7eb;border-radius:8px;overflow:auto;max-height:52vh}
.anx-tabla{width:100%;border-collapse:collapse;font-size:11.5px}
.anx-tabla th{position:sticky;top:0;background:#111;color:#fff;font-size:10px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;text-align:left;padding:7px 9px;white-space:nowrap}
.anx-tabla td{padding:6px 9px;border-bottom:1px solid #f1f3f6;vertical-align:top;font-weight:700}
.anx-tabla td.antes{color:#6b7280}
.anx-tabla td.que{color:#7a5a00;white-space:nowrap}
.anx-est{display:inline-block;margin-right:6px;font-size:9px;font-weight:900;text-transform:uppercase;border-radius:999px;padding:1px 7px}
.anx-est.libre{background:#e7f6ec;color:#15803d}
.anx-est.ocupado{background:#eef1f4;color:#475569}
.anx-pie{display:flex;justify-content:flex-end;gap:10px;padding:13px 20px;border-top:1px solid #e5e7eb;background:#fafbfc;border-radius:0 0 14px 14px}

/* La revisión de "Enlazar con Usuarios". */
.anx-enlace th.chk, .anx-enlace td.chk{width:34px;text-align:center}
.anx-enlace input[type=checkbox]{width:15px;height:15px;accent-color:#ffc107;cursor:pointer}
.anx-enlace td.que{white-space:normal;color:#374151}
.anx-enlace td.mono{white-space:nowrap}
.anx-todo-bien{background:#e7f6ec;border:1px solid #bbe5c8;color:#15803d;border-radius:8px;padding:10px 14px;font-weight:800}
.anx-avisos{margin-top:16px}
.anx-avisos h4{margin:0 0 8px;font-size:13px;font-weight:900;color:#111}
.anx-avisos h4 small{font-size:11px;font-weight:700;color:#8a949e;margin-left:6px}
.anx-aviso{border:1px solid #f0d68a;background:#fffdf3;border-radius:8px;padding:9px 12px;margin-bottom:8px}
.anx-aviso p{margin:0 0 6px;font-size:12px;color:#5b4a12}
.anx-aviso p b{color:#7a5a00}
.anx-lista{display:flex;flex-wrap:wrap;gap:6px}
.anx-lista span{background:#fff;border:1px solid #eadfb8;border-radius:6px;padding:2px 8px;font-size:11.5px;font-weight:700;color:#333}
.anx-lista span b{color:#7a5a00;margin-right:4px}

    </style>
</head>
<body class="<?= $puedeEditar ? 'modo-admin' : 'solo-lectura' ?>">
<?php include 'sidebar.php'; ?>

<main class="main-content">
    <section class="content">
        <?php if ($mensaje !== ''): ?>
            <div class="alerta <?= h($tipoMensaje) ?>"><?= h($mensaje) ?></div>
        <?php endif; ?>

        <div class="page-dos-columnas">

        <?php if ($puedeEditar): ?>
        <?php /* El maestro, fijo a la izquierda: el mismo diseño de usuarios,
                 equipos, impresoras, remotos y chips. */ ?>
        <div class="form-column">
            <section class="maestro">
                <div class="maestro-head">
                    <div class="maestro-title">
                        <h2><i class="fas fa-phone"></i> <span id="anexoMaestroTitulo">Agregar / editar anexo</span></h2>
                        <span id="anexoMaestroSub">Aprieta una fila del listado para cargarla acá.</span>
                    </div>
                    <button type="button" class="btn yellow admin-only" onclick="nuevoAnexoMaestro()" title="Dejar el formulario en blanco para agregar un anexo nuevo"><i class="fas fa-plus"></i> Nuevo</button>
                    <button type="button" class="btn gray" onclick="cerrarFichaAnexo()" title="Cerrar el panel (Esc)"><i class="fas fa-xmark"></i> Cerrar</button>
                </div>

                <form method="POST" id="formAnexo" autocomplete="off" class="cuerpo-maestro">
                    <input type="hidden" name="id" id="id">
                    <input type="hidden" name="volver" value="<?= h($volverQuery) ?>">

                    <?php /* Asignar un disponible: el número, a quién (una persona, que
                             queda en su ficha de Usuarios, o una sucursal si lo usan
                             varios) y la MAC del teléfono. Nada más. */ ?>
                    <div class="anx-entregar" id="anxEntregar" hidden>
                        <span class="rotulo" id="anxEntregarTitulo">Anexo</span>
                        <div class="anx-entregar-error" id="anxEntregarError" hidden></div>
                        <div class="anx-datos">
                            <div><span>Número</span><b class="mono" id="anxEntregarNumero">—</b></div>
                            <div><span>Sucursal</span><b id="anxEntregarSucursal">—</b></div>
                        </div>

                        <label>Asignar a</label>
                        <div class="anx-elegido" id="anxElegido" hidden>
                            <div><b id="anxElegidoNombre"></b><small id="anxElegidoDetalle"></small></div>
                            <button type="button" class="btn gray" onclick="anxElegir('', '')">Cambiar</button>
                        </div>
                        <div id="anxBuscador">
                            <input type="search" class="form-control" id="anxEntregarBusca" placeholder="Busca a la persona o la sucursal…"
                                   autocomplete="off" oninput="anxEntregarFiltrar()" onkeydown="anxEntregarTecla(event)">
                            <div class="anx-entregar-opciones" id="anxEntregarOpciones"></div>
                        </div>

                        <label for="anxEntregarMac">MAC del teléfono</label>
                        <input class="form-control mono" type="text" id="anxEntregarMac" placeholder="44:DB:D2:00:00:00" autocomplete="off"
                               onkeydown="if(event.key === 'Enter'){ event.preventDefault(); anxAsignar(); }" oninput="anxRevisarMac()">
                        <small class="anx-mac-repetida" id="anxMacRepetida" hidden></small>
                        <small class="ayuda">Viene en la etiqueta de atrás del teléfono. Si todavía no hay teléfono, déjala en blanco.</small>

                        <button type="button" class="btn yellow anx-asignar-btn" id="anxEntregarBoton" onclick="anxAsignar()" disabled><i class="fas fa-check"></i> Asignar</button>
                        <button type="button" class="anx-link" onclick="anxEditarAnexo()">Editar los datos del anexo</button>
                    </div>

                    <div class="form-grid">
                        <div>
                            <label>Número del anexo</label>
                            <input class="form-control" type="text" name="anexo" id="anexo" placeholder="Ej: 500" inputmode="numeric" required>
                        </div>
                        <div>
                            <label>Número completo</label>
                            <input class="form-control" type="text" name="numero" id="numero" placeholder="Ej: 224853500" inputmode="numeric">
                        </div>
                        <div>
                            <label>Sucursal donde está</label>
                            <?php /* Se elige de la lista: las sucursales del sistema (un compartido va
                                     enlazado a una de ellas) y, al final, las que el catálogo trae y no
                                     son del sistema. Se guarda en mayúsculas, como la planilla. */ ?>
                            <select class="form-control" name="sucursal" id="sucursal">
                                <option value="">— Sin sucursal —</option>
                                <?php foreach ($sucursalesOficiales as $s): ?>
                                    <option value="<?= h(mb_strtoupper($s, 'UTF-8')) ?>"><?= h($s) ?></option>
                                <?php endforeach; ?>
                                <?php foreach ($sucursalesFuera as $s): ?>
                                    <option value="<?= h($s) ?>"><?= h($s) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label>MAC del aparato</label>
                            <input class="form-control" type="text" name="mac" id="mac" placeholder="44:DB:D2:00:00:00">
                        </div>
                        <?php /* Las recepciones y los anexos de un puesto los usa cualquiera de
                                 ahí: marcados así, se le pueden dar a varias personas sin
                                 quitárselo a nadie. */ ?>
                        <label class="anexo-compartido-check">
                            <input type="checkbox" name="compartido" id="compartido" value="1">
                            <span><b>Compartido</b> — recepción o puesto: lo usan varias personas</span>
                        </label>
                        <div>
                            <label>Observación</label>
                            <textarea class="form-control" name="observacion" id="observacion" placeholder="Para qué es, o cualquier cosa que haya que recordar"></textarea>
                        </div>
                    </div>

                    <?php /* A quién está entregado no se escribe acá: se entrega en la
                             ficha de la persona, en el maestro de usuarios. Acá solo se
                             muestra, para que no haya dos lugares que digan lo mismo. */ ?>
                    <div class="anexo-quien-tiene" id="anexoQuienTiene" hidden>
                        <span class="rotulo">Asignado a</span>
                        <b id="anexoQuienNombre">—</b>
                        <small>Para quitarlo o pasarlo a otra persona, se hace en su ficha de Usuarios.</small>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn yellow" name="accion" value="guardar"><i class="fas fa-save"></i> Guardar</button>
                        <button type="button" class="btn gray" onclick="limpiarFormularioAnexo()"><i class="fas fa-rotate-left"></i> Limpiar</button>
                        <button type="submit" class="btn red delete-btn" id="btnEliminarAnexo" name="accion" value="eliminar" formnovalidate style="display:none" onclick="return confirm('¿Sacar este anexo del catálogo? Solo se puede si no lo tiene nadie.');"><i class="fas fa-trash"></i> Eliminar</button>
                    </div>
                </form>
                <?php /* Lo que se manda al elegir a quién entregarlo. */ ?>
                <form method="POST" id="formEntregar" hidden>
                    <input type="hidden" name="accion" value="entregar">
                    <input type="hidden" name="id" id="entregarId">
                    <input type="hidden" name="rut" id="entregarRut">
                    <input type="hidden" name="sucursal" id="entregarSucursal">
                    <input type="hidden" name="puesto" id="entregarPuesto">
                    <input type="hidden" name="mac" id="entregarMac">
                    <input type="hidden" name="volver" value="<?= h($volverQuery) ?>">
                </form>
            </section>
        </div>
        <?php endif; ?>

        <div class="table-column">
        <section class="maestro">
            <div class="maestro-head">
                <div class="maestro-title">
                    <h2><i class="fas fa-list"></i> Listado de Anexos</h2>
                    <span><?= count($filas) ?> anexo(s) a la vista<?= count($filas) !== $nTotal ? ' de ' . $nTotal : '' ?></span>
                </div>
                <div class="anexo-titulo-acciones">
                    <?php /* El botón dice lo que hace y se lleva los mismos filtros que
                             están puestos en el listado. */ ?>
                    <?php if ($puedeEditar): ?>
                        <?php /* La planilla "Anexos Contact Center" de Informática manda: se
                                 sube y primero se ve qué cambiaría. */ ?>
                        <button type="button" class="btn-planilla-anexo" onclick="abrirPlanillaAnexos()"
                                title="Subir la planilla Anexos Contact Center (Excel o CSV) para dejar el catálogo igual a ella">
                            <i class="fas fa-file-arrow-up"></i> Actualizar desde Excel
                        </button>
                        <?php /* Pone en la ficha de cada persona el anexo que le da la planilla. */ ?>
                        <a class="btn-planilla-anexo" href="anexos.php?enlazar=1"
                           title="Poner en la ficha de cada persona en Usuarios el anexo que le da la planilla. Primero muestra qué cambiaría.">
                            <i class="fas fa-link"></i> Enlazar con Usuarios
                        </a>
                    <?php endif; ?>
                    <a class="btn-excel-anexo" href="<?= h($urlExcel) ?>" title="Bajar a Excel lo que está a la vista">
                        <i class="fas fa-file-excel"></i> Exportar a Excel
                    </a>
                    <?php if ($puedeEditar): ?>
                        <button type="button" class="btn-nuevo-anexo" onclick="nuevoAnexoMaestro()">
                            <i class="fas fa-plus"></i> Nuevo anexo
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <?php /* Dos números y nada más: cuántos se pueden asignar y, de esos, cuántos
                     están libres del todo (ni persona, ni sucursal, ni teléfono). */ ?>
            <div class="resumen-anexos">
                <span class="fuerte libre">Disponibles <b><?= (int)$nLibres ?></b><?php if ($nLibres > 0): ?> <small title="El catálogo trae la MAC: hay un teléfono instalado">· <?= (int)$nLibresConTel ?> con teléfono</small><?php endif; ?></span>
                <span class="fuerte libre" title="Disponibles que no tienen nada: ni persona, ni sucursal, ni teléfono"><a href="anexos.php?estado=vacios">Libres <b><?= (int)$nVacios ?></b></a></span>
            </div>


            <div class="toolbar">
                <form method="GET" class="filtros-anexo">
                    <div class="busca">
                        <label>Buscar</label>
                        <input class="form-control" type="text" name="q" value="<?= h($q) ?>" placeholder="Anexo, persona, correo, sucursal, MAC u observación...">
                    </div>
                    <div>
                        <label>Disponible</label>
                        <select class="form-control" name="estado">
                            <?php /* Dos opciones y nada más: todos, o los libres (sin persona, ni
                                     sucursal, ni teléfono), igual que el número de arriba. */ ?>
                            <option value="">Todos</option>
                            <option value="vacios" <?= $fEstado === 'vacios' ? 'selected' : '' ?>>Libres</option>
                        </select>
                    </div>
                    <div>
                        <label>Sucursal</label>
                        <select class="form-control" name="sucursal">
                            <option value="">Todas</option>
                            <?php foreach ($sucursalesAnexo as $s): ?>
                                <option value="<?= h($s) ?>" <?= $fSuc === $s ? 'selected' : '' ?>><?= h($s) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn dark"><i class="fas fa-search"></i> Filtrar</button>
                    <a class="btn gray" href="anexos.php"><i class="fas fa-eraser"></i> Limpiar filtros</a>
                </form>
            </div>

            <div class="table-wrap">
                <?php if (!$filas): ?>
                    <div class="empty">
                        <?= $nTotal === 0
                            ? 'Todavía no hay anexos en el catálogo.'
                            : 'Ningún anexo calza con lo que se está filtrando.' ?>
                    </div>
                <?php else: ?>
                <table id="anexosTable">
                    <thead>
                        <tr>
                            <th class="col-num">#</th>
                            <th class="col-anexo">Anexo</th>
                            <th class="col-numero">Número</th>
                            <th style="width:34%;">Asignado a</th>
                            <th class="col-suc">Sucursal</th>
                            <th class="col-mac">MAC del aparato</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php $nFila = 0; ?>
                    <?php foreach ($filas as $f):
                        $nFila++;
                        $vacio = '<span class="vacio">—</span>';
                        $jsonEdit = [
                            'id'          => $f['id'],
                            'anexo'       => $f['anexo'],
                            'numero'      => $f['numero'],
                            'compartido'  => $f['compartido'] ? 1 : 0,
                            'sucursal'    => $f['sucursal_ver'],
                            'sucursal_sel' => $f['sucursal_sel'],
                            'mac'         => $f['mac'],
                            'observacion' => $f['observacion'],
                            'quien'       => $f['asignado'],   /* lo mismo que la columna: la persona o la sucursal */
                            'libre'       => $f['estado'] === 'libre' ? 1 : 0,
                            'mac_repetida' => implode(', ', array_diff($anexosPorMac[macClaveAnexos($f['mac'])] ?? [], [$f['anexo']])),
                        ];
                    ?>
                        <tr data-anexo-id="<?= (int)$f['id'] ?>"
                            <?php if ($puedeEditar): ?>data-record='<?= h(json_encode($jsonEdit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_APOS)) ?>' onclick="abrirFichaAnexo(this)" title="Aprieta la fila para cargar este anexo en el maestro"<?php endif; ?>>
                            <td class="col-num"><?= (int)$nFila ?></td>
                            <td class="col-anexo"><span class="mono"><b><?= h($f['anexo']) ?></b></span></td>
                            <td class="col-numero"><?= $f['numero'] !== '' ? '<span class="mono">' . h($f['numero']) . '</span>' : $vacio ?></td>
                            <?php
                                /* "Asignado a": solo el nombre de la persona, o de la sucursal si lo
                                   usan varios.
                                   Quiénes lo usan, el correo o si falta enlazar va en el título de
                                   la celda, al dejar el mouse encima. */
                                $dice = [];
                                if ($f['asignado_tipo'] === 'sucursal') {
                                    $dice[] = 'Lo usan varios en ' . $f['asignado'] . ($f['personas'] ? ': ' . implode(', ', $f['personas']) : '');
                                } else {
                                    if ($f['asignado'] !== '') $dice[] = $f['asignado'];
                                    if ($f['correo'] !== '') $dice[] = $f['correo'];
                                }
                                if ($f['asignado_tipo'] === 'sin_ficha' || $f['enlace'] === 'no_calza') $dice[] = $f['enlace_dice'];
                            ?>
                            <td class="col-asignado" title="<?= h(implode(' · ', $dice)) ?>">
                                <?php if ($f['asignado_tipo'] === ''): ?>
                                    <?php /* Disponible: se asigna de inmediato. */ ?>
                                    <?php if ($puedeEditar): ?>
                                        <button type="button" class="btn-entregar-fila" onclick="event.stopPropagation(); abrirFichaAnexo(this.closest('tr'))" title="Asignar este anexo a una persona o a una sucursal">Asignar</button>
                                    <?php else: ?><?= $vacio ?><?php endif; ?>
                                <?php elseif ($f['asignado_tipo'] === 'sucursal'): ?>
                                    <i class="fas fa-building asig-icono" title="Sucursal: lo usan varios"></i><b><?= h($f['asignado']) ?></b>
                                <?php elseif ($f['asignado_tipo'] === 'sin_dato'): ?>
                                    <span class="vacio">No dice a quién</span>
                                <?php else: ?>
                                    <i class="fas fa-user asig-icono" title="Persona"></i><b><?= h($f['asignado']) ?></b>
                                <?php endif; ?>
                            </td>

                            <td class="col-suc" title="<?= h($f['sucursal_ver']) ?>"><?= $f['sucursal_ver'] !== '' ? h($f['sucursal_ver']) : $vacio ?></td>
                            <td class="col-mac" title="<?= h($f['mac']) ?>"><?= $f['mac'] !== '' ? '<span class="mono">' . h($f['mac']) . '</span>' : $vacio ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
        </section>
        </div>

        </div>
    </section>
</main>

<?php if ($puedeEditar): ?>
<?php /* =========================================================
         SUBIR LA PLANILLA DE ANEXOS
         ========================================================= */ ?>
<div class="anx-fondo" id="anxPlanilla" aria-hidden="true">
    <form class="anx-ventana" method="POST" enctype="multipart/form-data">
        <input type="hidden" name="accion" value="importar_revisar">
        <div class="anx-cab">
            <h3><i class="fas fa-file-arrow-up"></i> Actualizar desde la planilla de anexos</h3>
            <button type="button" class="anx-cerrar" onclick="cerrarPlanillaAnexos()" title="Cerrar">&times;</button>
        </div>
        <div class="anx-cuerpo">
            <p>Sube la planilla <b>Anexos Contact Center</b> tal como está (Excel o CSV). Se toma de cada anexo
               el <b>número completo</b>, <b>quién lo usa</b> y la <b>sucursal</b>. Los anexos con varias personas,
               y los de un puesto como una recepción, quedan como <b>compartidos</b>.</p>
            <p class="anx-nota">Antes de guardar nada te muestra qué cambiaría. La MAC y la observación no se tocan.</p>
            <input class="form-control" type="file" name="planilla" accept=".xlsx,.csv" required>
        </div>
        <div class="anx-pie">
            <button type="button" class="btn gray" onclick="cerrarPlanillaAnexos()">Cancelar</button>
            <button type="submit" class="btn yellow"><i class="fas fa-magnifying-glass"></i> Revisar cambios</button>
        </div>
    </form>
</div>

<?php if ($vistaPrevia): ?>
<?php
    /* Lo que de verdad cambia (quién lo usa, estado, sucursal, compartido) va en la
       tabla. Lo que solo suma el número completo se cuenta aparte: la primera vez
       son todos. */
    $comp = $vistaPrevia['comparacion'];
    $importantes = array_values(array_filter($comp['cambios'], function ($c) {
        return $c['tipo'] === 'nuevo' || array_intersect($c['que'], ['estado', 'quién lo usa', 'sucursal', 'compartido']);
    }));
    $soloNumero = count(array_filter($comp['cambios'], fn($c) => $c['tipo'] !== 'nuevo'
        && !array_intersect($c['que'], ['estado', 'quién lo usa', 'sucursal', 'compartido'])));
    $estadoPalabra = fn($e) => strtoupper((string)$e) === 'LIBRE' ? 'Libre' : 'Ocupado';
?>
<div class="anx-fondo abierto" id="anxRevision" aria-hidden="false">
    <div class="anx-ventana anx-ancha">
        <div class="anx-cab">
            <h3><i class="fas fa-list-check"></i> Revisa antes de actualizar</h3>
            <a class="anx-cerrar" href="anexos.php" title="Cancelar">&times;</a>
        </div>
        <div class="anx-cuerpo">
            <p class="anx-nota">Planilla <b><?= h($vistaPrevia['archivo']) ?></b> · hoja «<?= h($vistaPrevia['hoja']) ?>» ·
               <?= (int)$vistaPrevia['filas'] ?> filas → <?= (int)$vistaPrevia['anexos'] ?> anexos.</p>
            <div class="anx-chips">
                <span class="fuerte">Cambia quién lo usa, el estado o la sucursal <b><?= count($importantes) ?></b></span>
                <span>Solo se les agrega el número <b><?= (int)$soloNumero ?></b></span>
                <?php if ($comp['nuevos']): ?><span>Anexos nuevos <b><?= (int)$comp['nuevos'] ?></b></span><?php endif; ?>
                <span>Compartidos <b><?= (int)$comp['compartidos'] ?></b></span>
                <?php if ($comp['iguales']): ?><span>Quedan igual <b><?= (int)$comp['iguales'] ?></b></span><?php endif; ?>
            </div>
            <?php if ($comp['repetidos']): ?>
                <p class="anx-nota">Venían repetidos en la planilla y se juntaron:
                    <?= h(implode(' · ', array_map(fn($r) => 'anexo ' . $r['anexo'] . ' (filas ' . implode(' y ', $r['filas']) . ')', $comp['repetidos']))) ?>.</p>
            <?php endif; ?>
            <?php if ($comp['no_vienen']): ?>
                <p class="anx-nota">En el catálogo pero no en la planilla (quedan como están): <?= h(implode(', ', $comp['no_vienen'])) ?>.</p>
            <?php endif; ?>

            <?php if ($importantes): ?>
            <div class="anx-tabla-caja">
                <table class="anx-tabla">
                    <thead><tr><th>Anexo</th><th>Número</th><th>Antes</th><th>Ahora</th><th>Qué cambia</th></tr></thead>
                    <tbody>
                    <?php foreach ($importantes as $c): $ah = $c['ahora']; $an = $c['antes']; ?>
                        <tr>
                            <td class="mono"><b><?= h($c['anexo']) ?></b></td>
                            <td class="mono"><?= h($ah['numero']) ?></td>
                            <td class="antes" title="<?= h($an['nombre_excel'] ?? '') ?>">
                                <?php if ($an): ?>
                                    <span class="anx-est <?= strtolower($estadoPalabra($an['estado_excel'])) ?>"><?= $estadoPalabra($an['estado_excel']) ?></span>
                                    <?= trim((string)$an['nombre_excel']) !== '' ? h($an['nombre_excel']) : '<span class="vacio">—</span>' ?>
                                <?php else: ?><span class="vacio">no estaba</span><?php endif; ?>
                            </td>
                            <td title="<?= h($ah['nombre']) ?>">
                                <span class="anx-est <?= strtolower($estadoPalabra($ah['estado'])) ?>"><?= $estadoPalabra($ah['estado']) ?></span>
                                <?php if ($ah['compartido']): ?><span class="es-compartido">compartido</span><?php endif; ?>
                                <?= $ah['nombre'] !== '' ? h($ah['nombre']) : '<span class="vacio">—</span>' ?>
                            </td>
                            <td class="que"><?= h(implode(', ', $c['que'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
        <form class="anx-pie" method="POST">
            <input type="hidden" name="accion" value="importar_aplicar">
            <input type="hidden" name="token" value="<?= h($vistaPrevia['token']) ?>">
            <a class="btn gray" href="anexos.php">Cancelar</a>
            <button type="submit" class="btn yellow"><i class="fas fa-check"></i> Aplicar a los <?= (int)$vistaPrevia['anexos'] ?> anexos</button>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($enlace !== null): ?>
<?php
    $accEnlace = $enlace['acciones'];
    $avEnlace  = $enlace['avisos'];
    $cuentaTipo = fn($tipo) => count(array_filter($accEnlace, fn($a) => $a['tipo'] === $tipo));
    $nAvisosEnlace = array_sum(array_map('count', $avEnlace));
    /* Lo que no se cambia solo: qué es y qué hacer, en palabras. */
    $gruposAviso = [
        'sin_ficha'    => ['No están en Usuarios', 'Si trabajan acá, créales su ficha y vuelve a enlazar. Si ya no, sácalos de la planilla.'],
        'bloqueados'   => ['Bloqueados en Usuarios', 'La planilla los tiene en un anexo, pero su ficha está bloqueada. Si ya no trabajan acá, sácalos de la planilla: si el anexo era solo suyo, queda libre.'],
        'repetidas'    => ['Fichas repetidas', 'Hay más de una ficha activa con ese nombre o correo y no se sabe cuál es. Bloquea la que sobra y vuelve a enlazar.'],
        'dos_anexos'   => ['En dos anexos propios', 'En la ficha queda uno solo; el otro sigue a su nombre en el catálogo.'],
        'otra_persona' => ['La planilla lo da a otra persona', 'En su ficha tienen un anexo que la planilla da a alguien que no está en Usuarios.'],
        'fuera'        => ['Anexo que no está en el catálogo', 'Lo tienen en su ficha, pero ese anexo no existe en la planilla.'],
        'sin_sucursal' => ['Compartidos sin sucursal', 'Un compartido va enlazado a su sucursal. Aprieta su fila en el listado y elige la sucursal de la lista.'],
        'varios'       => ['De una persona, pero lo usan varias', 'La planilla lo tiene a nombre de uno y con varios correos. Si es compartido, márcalo así en el maestro del anexo y queda enlazado a su sucursal.'],
    ];
    $textoAviso = function (string $grupo, array $x): string {
        if ($grupo === 'repetidas')    return $x['dato'] . ': ' . implode(' · ', $x['fichas']);
        if ($grupo === 'dos_anexos')   return $x['nombre'] . ' (anexos ' . implode(' y ', $x['anexos']) . '; queda el ' . $x['queda'] . ')';
        if ($grupo === 'otra_persona') return $x['nombre'] . ' (la planilla dice ' . $x['planilla'] . ')';
        return $x['nombre'];
    };
?>
<div class="anx-fondo abierto" id="anxEnlace" aria-hidden="false">
    <form class="anx-ventana anx-ancha" method="POST">
        <input type="hidden" name="accion" value="enlazar_aplicar">
        <div class="anx-cab">
            <h3><i class="fas fa-link"></i> Enlazar los anexos con las fichas de Usuarios</h3>
            <a class="anx-cerrar" href="anexos.php" title="Cerrar">&times;</a>
        </div>
        <div class="anx-cuerpo">
            <p>El anexo de una sola persona va a su ficha de Usuarios; los compartidos (recepciones) van enlazados a su
               sucursal, no a las personas. Así el anexo entregado queda a nombre de alguien en todas las pantallas, y el
               libre queda libre de verdad para dárselo a alguien nuevo.</p>
            <div class="anx-chips">
                <?php if ($cuentaTipo('pon')): ?><span class="fuerte">Se les pone su anexo <b><?= $cuentaTipo('pon') ?></b></span><?php endif; ?>
                <?php if ($cuentaTipo('cambia')): ?><span class="fuerte">Cambian de anexo <b><?= $cuentaTipo('cambia') ?></b></span><?php endif; ?>
                <?php if ($cuentaTipo('cat')): ?><span class="fuerte">El catálogo queda a nombre de quien lo tiene <b><?= $cuentaTipo('cat') ?></b></span><?php endif; ?>
                <?php if ($cuentaTipo('suc')): ?><span class="fuerte">Compartidos a su sucursal <b><?= $cuentaTipo('suc') ?></b></span><?php endif; ?>
                <span>Ya estaban bien <b><?= (int)$enlace['ya_estan'] ?></b></span>
                <?php if ($nAvisosEnlace): ?><span>Para revisar a mano <b><?= (int)$nAvisosEnlace ?></b></span><?php endif; ?>
            </div>

            <?php if (!$accEnlace): ?>
                <p class="anx-todo-bien"><i class="fas fa-circle-check"></i> Todo enlazado: las fichas de Usuarios dicen lo mismo que la planilla.</p>
            <?php else: ?>
            <p class="anx-nota">Desmarca lo que no quieras cambiar. En cada ficha se escriben solo el anexo y la MAC del teléfono; lo demás no se toca.</p>
            <div class="anx-tabla-caja">
                <table class="anx-tabla anx-enlace">
                    <thead><tr>
                        <th class="chk"><input type="checkbox" id="anxEnlaceTodos" checked onclick="marcarTodoEnlace(this.checked)" title="Marcar o desmarcar todos"></th>
                        <th>Anexo</th><th>A quién</th><th>Hoy</th><th>Qué pasa</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($accEnlace as $a):
                        if ($a['tipo'] === 'cat') {
                            $que = 'La planilla lo tenía ' . $a['antes'] . ', pero ya está en su ficha: el catálogo queda a su nombre.';
                        } elseif ($a['tipo'] === 'suc') {
                            $que = 'Es compartido y no dice su sucursal, pero su nombre sí: queda enlazado a la sucursal ' . $a['sucursal'] . '.';
                        } else {
                            $que = ($a['tipo'] === 'cambia' ? 'Pasa del ' . $a['antes'] . ' al ' . $a['anexo'] : 'Se le pone el ' . $a['anexo'])
                                 . ($a['mac'] !== '' && $a['mac'] !== $a['mac_antes'] ? ' y la MAC de su teléfono' : '') . '.';
                            if ($a['quitar']) $que .= ' Se le quita a ' . implode(', ', array_map(fn($q) => $q['nombre'] . ($q['activo'] ? '' : ' (bloqueada)'), $a['quitar'])) . '.';
                            if ($a['nota_mac'] !== '') $que .= ' ' . $a['nota_mac'];
                        }
                    ?>
                        <tr>
                            <td class="chk"><input type="checkbox" name="claves[]" value="<?= h($a['clave']) ?>" checked onchange="contarEnlace()"></td>
                            <td class="mono"><b><?= h($a['anexo']) ?></b><?php if ($a['compartido']): ?> <span class="es-compartido">compartido</span><?php endif; ?></td>
                            <td><?= h($a['nombre']) ?></td>
                            <td class="antes"><?php
                                if ($a['tipo'] === 'pon')     echo '<span class="vacio">sin anexo en su ficha</span>';
                                elseif ($a['tipo'] === 'suc') echo '<span class="vacio">sin sucursal</span>';
                                elseif ($a['tipo'] === 'cat') echo 'Anexo ' . h($a['anexo']) . ' en su ficha';
                                else                            echo 'Anexo ' . h($a['antes']) . ' en su ficha';
                            ?></td>
                            <td class="que"><?= h($que) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>

            <?php if ($nAvisosEnlace): ?>
            <div class="anx-avisos">
                <h4>Para revisar a mano <small>esto no se cambia solo</small></h4>
                <?php foreach ($gruposAviso as $grupo => [$tituloAviso, $explica]): if (!$avEnlace[$grupo]) continue; ?>
                    <div class="anx-aviso">
                        <p><b><?= h($tituloAviso) ?> (<?= count($avEnlace[$grupo]) ?>)</b> <?= h($explica) ?></p>
                        <div class="anx-lista">
                            <?php foreach ($avEnlace[$grupo] as $x): ?>
                                <span><b class="mono"><?= h($x['anexo'] ?? '') ?></b> <?= h($textoAviso($grupo, $x)) ?></span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <div class="anx-pie">
            <a class="btn gray" href="anexos.php"><?= $accEnlace ? 'Cancelar' : 'Cerrar' ?></a>
            <?php if ($accEnlace): ?>
                <button type="submit" class="btn yellow" id="anxEnlaceAplicar"><i class="fas fa-check"></i> Aplicar <span id="anxEnlaceCuenta"><?= count($accEnlace) ?></span> cambio(s)</button>
            <?php endif; ?>
        </div>
    </form>
</div>
<?php endif; ?>
<?php endif; ?>

<script>
/* Enlazar con Usuarios: marcar o desmarcar todo, y contar lo marcado. */
function marcarTodoEnlace(si){
    document.querySelectorAll('#anxEnlace input[name="claves[]"]').forEach(c => { c.checked = si; });
    contarEnlace();
}
function contarEnlace(){
    const todas = document.querySelectorAll('#anxEnlace input[name="claves[]"]').length;
    const marcadas = document.querySelectorAll('#anxEnlace input[name="claves[]"]:checked').length;
    const cuenta = document.getElementById('anxEnlaceCuenta');
    if(cuenta) cuenta.textContent = marcadas;
    const btn = document.getElementById('anxEnlaceAplicar');
    if(btn) btn.disabled = marcadas === 0;
    const todos = document.getElementById('anxEnlaceTodos');
    if(todos){ todos.checked = marcadas === todas; todos.indeterminate = marcadas > 0 && marcadas < todas; }
}

/* La ventana para subir la planilla de anexos. */
function abrirPlanillaAnexos(){
    const v = document.getElementById('anxPlanilla');
    if(v){ v.classList.add('abierto'); v.setAttribute('aria-hidden', 'false'); }
}
function cerrarPlanillaAnexos(){
    const v = document.getElementById('anxPlanilla');
    if(v){ v.classList.remove('abierto'); v.setAttribute('aria-hidden', 'true'); }
}

function setValAnexo(id, valor){
    const el = document.getElementById(id);
    if(el) el.value = valor || '';
}

/* Deja dicho arriba del maestro qué anexo se está editando. */
function textoMaestroAnexo(d){
    const sub = document.getElementById('anexoMaestroSub');
    if(!sub) return;
    if(!d){
        sub.textContent = 'Aprieta una fila del listado para cargarla acá.';
        return;
    }
    const partes = ['Anexo ' + (d.anexo || '?')];
    if(d.sucursal) partes.push(d.sucursal);
    sub.textContent = 'Editando: ' + partes.join(' · ');
}

/* Marca en el listado la fila que se está editando. */
function marcarFilaAnexo(id){
    document.querySelectorAll('#anexosTable tbody tr.fila-en-maestro')
        .forEach(tr => tr.classList.remove('fila-en-maestro'));
    const clave = String(id || '').trim();
    if(clave === '') return;
    const fila = document.querySelector('#anexosTable tbody tr[data-anexo-id="' + clave + '"]');
    if(fila) fila.classList.add('fila-en-maestro');
}

/* Quién lo tiene se muestra, no se edita: eso se hace en la ficha de la persona. */
function pintarQuienTiene(nombre){
    const caja = document.getElementById('anexoQuienTiene');
    const dato = document.getElementById('anexoQuienNombre');
    if(!caja || !dato) return;
    const n = String(nombre || '').trim();
    if(n === ''){
        caja.hidden = true;
        return;
    }
    dato.textContent = n;
    caja.hidden = false;
}

/* El maestro del anexo entra por la derecha. */
function abrirPanelAnexo(){
    const c = document.querySelector('.page-dos-columnas .form-column');
    if(c) c.classList.add('abierta');
}
function cerrarFichaAnexo(){
    const c = document.querySelector('.page-dos-columnas .form-column');
    if(c) c.classList.remove('abierta');
    marcarFilaAnexo('');
}
document.addEventListener('keydown', function(e){
    if(e.key !== 'Escape' || document.querySelector('.anx-fondo.abierto')) return;
    cerrarFichaAnexo();
});

/* ---------- Asignar un disponible ---------- */
const ANX_PERSONAS = <?= json_encode($personasEntregar, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;
const ANX_SUCURSALES = <?= json_encode($puedeEditar ? $sucursalesOficiales : [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
let anxEntregando = null;   /* el anexo que se está asignando */
let anxElegido = null;      /* la persona o la sucursal elegida */
let anxMarcada = -1;
function anxSinTildes(t){ return String(t || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); }
function anxEsc(t){ return String(t == null ? '' : t).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }

/* El título del panel dice qué se está haciendo. */
function tituloPanelAnexo(texto){
    const t = document.getElementById('anexoMaestroTitulo');
    if(t) t.textContent = texto;
}

/* Con un disponible cargado, el panel es solo para asignarlo: el número, a quién
   y la MAC. Los datos del anexo se editan aparte, con "Editar los datos". */
function mostrarEntregar(si, d){
    const caja = document.getElementById('anxEntregar');
    const form = document.getElementById('formAnexo');
    if(!caja) return;
    caja.hidden = !si;
    if(form) form.classList.toggle('modo-asignar', !!si);
    anxEntregando = si ? d : null;
    tituloPanelAnexo(si ? 'Asignar anexo' : (d ? 'Editar anexo' : 'Agregar / editar anexo'));
    if(!si) return;
    document.getElementById('anxEntregarTitulo').textContent = 'Anexo ' + (d.anexo || '');
    document.getElementById('anxEntregarNumero').textContent = d.numero || '—';
    document.getElementById('anxEntregarSucursal').textContent = d.sucursal || '—';
    document.getElementById('anxEntregarMac').value = d.mac || '';
    document.getElementById('anxEntregarError').hidden = true;
    anxRevisarMac();
    anxElegir('', '');
}

/* Desde el panel de asignar, para cambiar el número, la sucursal o la MAC. */
function anxEditarAnexo(){
    const d = anxEntregando;
    mostrarEntregar(false, d || {});
    const campo = document.getElementById('numero');
    if(campo) campo.focus();
}

/* Primero las personas cuyo nombre (o apellido) empieza con lo escrito, después
   las que lo tienen en el cargo, el área o la sucursal; abajo las sucursales. */
function anxEntregarFiltrar(){
    const caja = document.getElementById('anxEntregarOpciones');
    const busca = anxSinTildes(document.getElementById('anxEntregarBusca').value.trim());
    anxMarcada = -1;
    if(busca === ''){
        caja.innerHTML = '<div class="anx-entregar-nada">Escribe el nombre de la persona o de una sucursal.</div>';
        return;
    }
    const empiezan = [], contienen = [];
    ANX_PERSONAS.forEach(p => {
        const n = anxSinTildes(p.nombre);
        if(n.indexOf(busca) === 0 || n.indexOf(' ' + busca) !== -1) empiezan.push(p);
        else if((n + ' ' + anxSinTildes(p.detalle)).indexOf(busca) !== -1) contienen.push(p);
    });
    const personas = empiezan.concat(contienen);
    const sucursales = ANX_SUCURSALES.filter(s => anxSinTildes(s).indexOf(busca) !== -1);
    let html = '';
    if(personas.length){
        html += '<div class="anx-entregar-grupo">Personas</div>' + personas.slice(0, 60).map(p =>
            '<button type="button" data-rut="' + anxEsc(p.rut) + '" onclick="anxElegir(this.dataset.rut, \'\')">' +
            '<b>' + anxEsc(p.nombre) + '</b><small>' + anxEsc([p.detalle, p.anexo ? 'ya tiene el ' + p.anexo : ''].filter(Boolean).join(' · ') || 'Sin cargo ni área') + '</small></button>').join('');
        if(personas.length > 60) html += '<div class="anx-entregar-nada">Hay ' + (personas.length - 60) + ' más: escribe para acotar.</div>';
    }
    if(sucursales.length){
        html += '<div class="anx-entregar-grupo">Sucursales (lo usan varios)</div>' + sucursales.map(s =>
            '<button type="button" data-suc="' + anxEsc(s) + '" onclick="anxElegir(\'\', this.dataset.suc)">' +
            '<b>' + anxEsc(s) + '</b><small>Recepción o puesto de la sucursal</small></button>').join('');
    }
    caja.innerHTML = html || '<div class="anx-entregar-nada">No hay ninguna persona activa ni sucursal con ese nombre.</div>';
}

/* Flechas para recorrer, Enter para elegir (sin mandar el formulario del anexo). */
function anxEntregarTecla(e){
    const ops = Array.from(document.querySelectorAll('#anxEntregarOpciones button'));
    if(e.key === 'Enter'){
        e.preventDefault();
        const o = ops[anxMarcada >= 0 ? anxMarcada : 0];
        if(o) o.click();
        return;
    }
    if(e.key === 'Escape' && e.target.value !== ''){
        e.preventDefault(); e.stopPropagation();
        e.target.value = '';
        anxEntregarFiltrar();
        return;
    }
    if((e.key === 'ArrowDown' || e.key === 'ArrowUp') && ops.length){
        e.preventDefault();
        anxMarcada += e.key === 'ArrowDown' ? 1 : -1;
        if(anxMarcada < 0) anxMarcada = ops.length - 1;
        if(anxMarcada >= ops.length) anxMarcada = 0;
        ops.forEach((o, k) => o.classList.toggle('marcado', k === anxMarcada));
        ops[anxMarcada].scrollIntoView({block: 'nearest'});
    }
}

/* Elegir a quién: queda a la vista con "Cambiar", y el foco pasa a la MAC (o al
   botón, si la MAC ya está). Sin nada elegido, vuelve el buscador. */
function anxElegir(rut, suc){
    anxElegido = null;
    if(rut){
        const p = ANX_PERSONAS.find(x => String(x.rut) === String(rut));
        if(p) anxElegido = {rut: p.rut, nombre: p.nombre, detalle: p.detalle, anexo: p.anexo};
    } else if(suc){
        anxElegido = {sucursal: suc, nombre: suc, detalle: 'Sucursal: lo usan varios', anexo: ''};
    }
    const elegido = document.getElementById('anxElegido');
    const buscador = document.getElementById('anxBuscador');
    document.getElementById('anxEntregarBoton').disabled = !anxElegido;
    if(anxElegido){
        document.getElementById('anxElegidoNombre').textContent = anxElegido.nombre;
        document.getElementById('anxElegidoDetalle').textContent =
            [anxElegido.detalle, anxElegido.anexo ? 'ya tiene el ' + anxElegido.anexo : ''].filter(Boolean).join(' · ');
        elegido.hidden = false;
        buscador.hidden = true;
        const mac = document.getElementById('anxEntregarMac');
        setTimeout(() => (mac.value.trim() === '' ? mac : document.getElementById('anxEntregarBoton')).focus(), 30);
        return;
    }
    elegido.hidden = true;
    buscador.hidden = false;
    const busca = document.getElementById('anxEntregarBusca');
    busca.value = '';
    anxEntregarFiltrar();
    setTimeout(() => busca.focus(), 60);
}

/* Si la MAC que trae el catálogo está también en otro anexo, se avisa bajo el
   campo. Si se escribe otra, el aviso se va. */
function anxRevisarMac(){
    const aviso = document.getElementById('anxMacRepetida');
    const d = anxEntregando;
    if(!aviso) return;
    const clave = v => String(v || '').replace(/[^0-9a-f]/gi, '').toUpperCase();
    const igual = d && d.mac && clave(document.getElementById('anxEntregarMac').value) === clave(d.mac);
    if(igual && d.mac_repetida){
        aviso.textContent = 'Ojo: esta MAC también está en el anexo ' + d.mac_repetida + '. Revisa la etiqueta del teléfono; igual se puede asignar.';
        aviso.hidden = false;
    } else {
        aviso.hidden = true;
    }
}

/* Si asignar falló, se vuelve a abrir ese anexo con el error dentro del panel. */
document.addEventListener('DOMContentLoaded', function(){
    const p = new URLSearchParams(location.search);
    const id = p.get('abrir');
    if(!id) return;
    const fila = document.querySelector('#anexosTable tbody tr[data-anexo-id="' + CSS.escape(id) + '"]');
    if(fila) abrirFichaAnexo(fila);
    if(fila && (p.get('a_rut') || p.get('a_suc'))) anxElegir(p.get('a_rut') || '', p.get('a_suc') || '');
    if(fila && p.get('a_mac') !== null){
        document.getElementById('anxEntregarMac').value = p.get('a_mac');
        anxRevisarMac();
        setTimeout(() => { const m = document.getElementById('anxEntregarMac'); m.focus(); m.select(); }, 80);
    }
    const caja = document.getElementById('anxEntregarError');
    if(caja && p.get('tipo') === 'bad' && p.get('msg')){
        caja.textContent = p.get('msg');
        caja.hidden = false;
    }
    /* Que al recargar no se vuelva a abrir. */
    ['abrir', 'a_rut', 'a_suc', 'a_mac'].forEach(k => p.delete(k));
    history.replaceState(null, '', location.pathname + (p.toString() ? '?' + p.toString() : ''));
});

/* Asignar: se revisa la MAC y, si la persona ya tenía otro anexo, se pregunta. */
function anxAsignar(){
    const d = anxEntregando, e = anxElegido;
    if(!d || !e) return;
    const campoMac = document.getElementById('anxEntregarMac');
    const mac = campoMac.value.trim();
    if(mac !== '' && mac.replace(/[^0-9a-f]/gi, '').length !== 12){
        alert('La MAC tiene que tener 12 letras o números, como 44:DB:D2:64:E9:D8.');
        campoMac.focus();
        return;
    }
    if(e.rut && e.anexo && e.anexo !== String(d.anexo)
       && !confirm(e.nombre + ' ya tiene el anexo ' + e.anexo + '.\n\n¿Le cambias al ' + d.anexo + '? Deja de tener el ' + e.anexo + '.')) return;
    document.getElementById('entregarId').value = d.id;
    document.getElementById('entregarRut').value = e.rut || '';
    document.getElementById('entregarSucursal').value = e.sucursal || '';
    document.getElementById('entregarMac').value = mac;
    document.getElementById('anxEntregarBoton').disabled = true;
    document.getElementById('formEntregar').submit();
}

function limpiarFormularioAnexo(){
    const form = document.getElementById('formAnexo');
    if(form) form.reset();
    mostrarEntregar(false);
    setValAnexo('id', '');
    const btn = document.getElementById('btnEliminarAnexo');
    if(btn) btn.style.display = 'none';
    pintarQuienTiene('');
    marcarFilaAnexo('');
    textoMaestroAnexo(null);
}

/* Botón "Nuevo": deja el maestro en blanco y pone el foco en el número. */
function nuevoAnexoMaestro(){
    limpiarFormularioAnexo();
    abrirPanelAnexo();
    tituloPanelAnexo('Nuevo anexo');
    const sub = document.getElementById('anexoMaestroSub');
    if(sub) sub.textContent = 'Anexo nuevo: escribe el número y guarda.';
    const campo = document.getElementById('anexo');
    if(campo) campo.focus();
}

/* Se aprieta una fila y sus datos pasan al maestro. Vienen con la fila, así que
   no hay que pedir nada al servidor. */
function abrirFichaAnexo(tr){
    if(!tr) return;
    let d = null;
    try { d = JSON.parse(tr.getAttribute('data-record') || 'null'); } catch(e){ d = null; }
    if(!d) return;

    setValAnexo('id', d.id);
    setValAnexo('anexo', d.anexo);
    setValAnexo('numero', d.numero);
    const comp = document.getElementById('compartido');
    if(comp) comp.checked = Number(d.compartido) === 1;
    setValAnexo('sucursal', d.sucursal_sel != null ? d.sucursal_sel : d.sucursal);
    setValAnexo('mac', d.mac);
    setValAnexo('observacion', d.observacion);
    pintarQuienTiene(d.quien);

    const btn = document.getElementById('btnEliminarAnexo');
    if(btn) btn.style.display = '';

    marcarFilaAnexo(d.id);
    textoMaestroAnexo(d);

    /* Se abre el panel; si está disponible, listo para asignarlo. */
    abrirPanelAnexo();
    mostrarEntregar(Number(d.libre) === 1, d);
}
</script>
</body>
</html>