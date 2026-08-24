<?php
require 'conexion.php';
require 'auth.php';
require 'remoto_lib.php';   /* la clave del remoto es de la cuenta, no de la persona */

/*
    remotos.php
    CRUD de remotos / Terminal Server.

    Mejora agregada:
    - Permite seleccionar una credencial remota desde la tabla escritorios_remotos.
    - Al elegirla, rellena usuario remoto, servidor, clave e IP.
    - Permite asignarla a un usuario activo de la tabla usuarios.
    - Permite que una misma credencial remota sea usada por 2, 3 o más usuarios.
    - No consume ni mueve el registro de escritorios_remotos al guardar.
      Esa tabla queda como catálogo/stock de credenciales.
    - No mezcla SAP con escritorio remoto.
*/

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function normalizarRut($rut) {
    return trim(str_replace(['.', ' '], '', (string)$rut));
}

function normalizarTexto($txt) {
    $txt = mb_strtolower(trim((string)$txt), 'UTF-8');
    $txt = str_replace(
        ['á','é','í','ó','ú','ñ','ü'],
        ['a','e','i','o','u','n','u'],
        $txt
    );
    $txt = preg_replace('/[^a-z0-9 ]+/u', ' ', $txt);
    $txt = preg_replace('/\s+/', ' ', $txt);
    return trim($txt);
}

function esUsuarioActivoWhere($alias = '') {
    $p = $alias !== '' ? $alias . '.' : '';
    return "
        (
            {$p}bloqueado IS NULL
            OR TRIM({$p}bloqueado) = ''
            OR LOWER(TRIM({$p}bloqueado)) IN ('no', '0', 'activo')
        )
        AND (
            {$p}f_desvinculado IS NULL
            OR TRIM({$p}f_desvinculado) = ''
            OR {$p}f_desvinculado = '0000-00-00'
        )
    ";
}


/*
    Mantiene sincronizado el maestro escritorios_remotos con los mismos campos
    utilizados en el Excel:
    Sucursal, Nombre, cargo, Usuario Nuevo, Claves, Servidor e ip del servidor.

    La tabla remotos sigue guardando las asignaciones visibles por usuario.
    La tabla escritorios_remotos queda como maestro de credenciales.
*/
function sincronizarMaestroRemoto(PDO $pdo, array $datos, $escritorioRemotoId = '') {
    $usuarioRemoto = trim((string)($datos['usuario'] ?? ''));
    $servidor = trim((string)($datos['servidor'] ?? ''));
    $ipServidor = trim((string)($datos['asignado_3'] ?? ''));
    $claveRemoto = trim((string)($datos['clave_remoto'] ?? ''));
    $nombre = trim((string)($datos['asignado_1'] ?? ''));
    $sucursal = trim((string)($datos['asignado_2'] ?? ''));
    $cargo = trim((string)($datos['tipo_conexion'] ?? ''));

    if ($usuarioRemoto === '' || $servidor === '') {
        return null;
    }

    try {
        $idMaestro = (int)$escritorioRemotoId;

        // Si se eligió una credencial existente, solo actualiza los datos técnicos.
        // No cambia Nombre/Sucursal/Cargo porque una credencial puede ser compartida.
        if ($idMaestro > 0) {
            $stmt = $pdo->prepare("
                UPDATE escritorios_remotos
                SET usuario_remoto = ?, clave_remoto = ?, servidor = ?, ip_servidor = ?
                WHERE id = ?
            ");
            $stmt->execute([$usuarioRemoto, $claveRemoto, $servidor, $ipServidor, $idMaestro]);
            return $idMaestro;
        }

        // Busca si la credencial ya existe para evitar duplicarla en el maestro.
        $stmtBuscar = $pdo->prepare("
            SELECT id
            FROM escritorios_remotos
            WHERE TRIM(COALESCE(usuario_remoto, '')) = ?
              AND TRIM(COALESCE(servidor, '')) = ?
              AND (
                    TRIM(COALESCE(ip_servidor, '')) = ?
                    OR (? = '' AND TRIM(COALESCE(ip_servidor, '')) = '')
                  )
            ORDER BY id ASC
            LIMIT 1
        ");
        $stmtBuscar->execute([$usuarioRemoto, $servidor, $ipServidor, $ipServidor]);
        $idExistente = (int)($stmtBuscar->fetchColumn() ?: 0);

        if ($idExistente > 0) {
            // Completa campos vacíos del maestro sin pisar información ya registrada.
            $stmtCompletar = $pdo->prepare("
                UPDATE escritorios_remotos
                SET clave_remoto = CASE WHEN ? <> '' THEN ? ELSE clave_remoto END,
                    ip_servidor = CASE WHEN ? <> '' THEN ? ELSE ip_servidor END,
                    nombre_usuario = CASE WHEN TRIM(COALESCE(nombre_usuario, '')) = '' THEN ? ELSE nombre_usuario END,
                    nombre_normalizado = CASE WHEN TRIM(COALESCE(nombre_normalizado, '')) = '' THEN ? ELSE nombre_normalizado END,
                    sucursal = CASE WHEN TRIM(COALESCE(sucursal, '')) = '' THEN ? ELSE sucursal END,
                    cargo = CASE WHEN TRIM(COALESCE(cargo, '')) = '' THEN ? ELSE cargo END
                WHERE id = ?
            ");
            $stmtCompletar->execute([
                $claveRemoto, $claveRemoto,
                $ipServidor, $ipServidor,
                $nombre,
                normalizarTexto($nombre),
                $sucursal,
                $cargo,
                $idExistente
            ]);
            return $idExistente;
        }

        $estado = $nombre !== '' ? 'activo' : 'libre';
        $stmtInsertar = $pdo->prepare("
            INSERT INTO escritorios_remotos
                (rut_usuario, nombre_usuario, nombre_normalizado, sucursal, cargo, usuario_remoto, clave_remoto, servidor, ip_servidor, estado, observacion)
            VALUES
                (NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmtInsertar->execute([
            $nombre,
            normalizarTexto($nombre),
            $sucursal,
            $cargo,
            $usuarioRemoto,
            $claveRemoto,
            $servidor,
            $ipServidor,
            $estado,
            'Creado manualmente desde remotos.php'
        ]);

        return (int)$pdo->lastInsertId();
    } catch (Throwable $e) {
        // No bloquea la asignación si el maestro tiene una estructura distinta.
        return null;
    }
}

$mensaje = '';
$error = '';

// ==========================================
// PROCESAMIENTO CRUD
// ==========================================
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    bloquearSiNoAdmin();
    $id = trim((string)($_POST['id'] ?? ''));
    $escritorio_remoto_id = trim((string)($_POST['escritorio_remoto_id'] ?? ''));
    $asignar_rut = normalizarRut($_POST['asignar_rut'] ?? '');

    // Captura de datos del formulario
    $usuario = trim((string)($_POST['usuario'] ?? ''));
    $servidor = trim((string)($_POST['servidor'] ?? ''));
    $tipo_conexion = trim((string)($_POST['tipo_conexion'] ?? ''));
    $usuario_sap = trim((string)($_POST['usuario_sap'] ?? ''));
    $clave_remoto = trim((string)($_POST['clave_remoto'] ?? ''));
    $clave_sap = trim((string)($_POST['clave_sap'] ?? ''));
    $asignado_1 = trim((string)($_POST['asignado_1'] ?? ''));
    $asignado_2 = trim((string)($_POST['asignado_2'] ?? ''));
    $asignado_3 = trim((string)($_POST['asignado_3'] ?? ''));

    try {
        $pdo->beginTransaction();

        $remotoAnterior = null;
        if ($id !== '') {
            try {
                $stmtAnterior = $pdo->prepare("SELECT usuario, servidor, asignado_1, asignado_2 FROM remotos WHERE id = ? LIMIT 1");
                $stmtAnterior->execute([$id]);
                $remotoAnterior = $stmtAnterior->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (PDOException $e) {
                $remotoAnterior = null;
            }
        }

        $usuarioAsignado = null;

        if ($asignar_rut !== '') {
            $stmtUser = $pdo->prepare("
                SELECT rut, dv, nombre, sucursal, area, cargo, correo
                FROM usuarios
                WHERE rut = ?
                  AND " . esUsuarioActivoWhere() . "
                LIMIT 1
            ");
            $stmtUser->execute([$asignar_rut]);
            $usuarioAsignado = $stmtUser->fetch(PDO::FETCH_ASSOC) ?: null;

            if ($usuarioAsignado) {
                // Asignación visible del remoto.
                $asignado_1 = trim((string)$usuarioAsignado['nombre']);
                $asignado_2 = trim((string)$usuarioAsignado['sucursal']);

                // Si el cargo/tipo viene vacío, usa cargo del usuario.
                if ($tipo_conexion === '') {
                    $tipo_conexion = trim((string)($usuarioAsignado['cargo'] ?? ''));
                }
            }
        }

        // Si seleccionaron un remoto libre, lo usamos como fuente principal de credenciales remotas.
        $remotoLibre = null;
        if ($escritorio_remoto_id !== '') {
            $stmtLibre = $pdo->prepare("
                SELECT *
                FROM escritorios_remotos
                WHERE id = ?
                LIMIT 1
            ");
            $stmtLibre->execute([$escritorio_remoto_id]);
            $remotoLibre = $stmtLibre->fetch(PDO::FETCH_ASSOC) ?: null;

            if ($remotoLibre) {
                if ($usuario === '') $usuario = trim((string)($remotoLibre['usuario_remoto'] ?? ''));
                if ($clave_remoto === '') $clave_remoto = trim((string)($remotoLibre['clave_remoto'] ?? ''));
                if ($servidor === '') $servidor = trim((string)($remotoLibre['servidor'] ?? ''));
                if ($asignado_3 === '') $asignado_3 = trim((string)($remotoLibre['ip_servidor'] ?? ''));

                if ($tipo_conexion === '') {
                    $tipo_conexion = trim((string)($remotoLibre['cargo'] ?? ''));
                }

                if ($asignado_2 === '') {
                    $asignado_2 = trim((string)($remotoLibre['sucursal'] ?? ''));
                }

                if ($asignado_1 === '') {
                    $asignado_1 = trim((string)($remotoLibre['nombre_usuario'] ?? ''));
                }
            }
        }

        if ($asignado_3 === '' && $usuario !== '') {
            try {
                $sqlIpCatalogo = "
                    SELECT ip_servidor
                    FROM escritorios_remotos
                    WHERE TRIM(COALESCE(usuario_remoto, '')) = ?
                      AND TRIM(COALESCE(ip_servidor, '')) <> ''
                ";
                $paramsIpCatalogo = [$usuario];

                if ($servidor !== '') {
                    $sqlIpCatalogo .= " AND TRIM(COALESCE(servidor, '')) = ?";
                    $paramsIpCatalogo[] = $servidor;
                }

                if ($clave_remoto !== '') {
                    $sqlIpCatalogo .= " AND TRIM(COALESCE(clave_remoto, '')) = ?";
                    $paramsIpCatalogo[] = $clave_remoto;
                }

                $sqlIpCatalogo .= " ORDER BY FIELD(estado, 'activo', 'libre', 'revisar', 'sin_match', 'duplicado'), id ASC LIMIT 1";
                $stmtIpCatalogo = $pdo->prepare($sqlIpCatalogo);
                $stmtIpCatalogo->execute($paramsIpCatalogo);
                $ipCatalogo = trim((string)($stmtIpCatalogo->fetchColumn() ?: ''));
                if ($ipCatalogo !== '') {
                    $asignado_3 = $ipCatalogo;
                }
            } catch (PDOException $e) {
                // No bloquea el guardado si cambia la tabla escritorios_remotos.
            }
        }

        if ($usuario === '' || $servidor === '') {
            throw new Exception('Debes indicar al menos Usuario remoto y Servidor.');
        }

        /*
            Una misma credencial remota puede ser compartida por 2, 3 o más usuarios.
            Si estás editando un registro existente y eliges otro usuario activo,
            NO se debe mover ese registro desde el usuario anterior. En ese caso
            se crea un registro nuevo en remotos para el nuevo usuario.
        */
        if ($id !== '' && $usuarioAsignado) {
            try {
                $stmtActualRemoto = $pdo->prepare("SELECT asignado_1 FROM remotos WHERE id = ? LIMIT 1");
                $stmtActualRemoto->execute([$id]);
                $asignadoActual = trim((string)($stmtActualRemoto->fetchColumn() ?: ''));
                $asignadoNuevo = trim((string)($usuarioAsignado['nombre'] ?? ''));

                if ($asignadoActual !== '' && $asignadoNuevo !== '' && mb_strtolower($asignadoActual, 'UTF-8') !== mb_strtolower($asignadoNuevo, 'UTF-8')) {
                    $id = ''; // fuerza INSERT, no UPDATE, para no pisar el usuario anterior
                }
            } catch (PDOException $e) {
                // Si falla la validación, mantiene el flujo normal.
            }
        }

        if ($id === '') {
            // INSERTAR NUEVO REGISTRO
            $sql = "INSERT INTO remotos (usuario, servidor, tipo_conexion, usuario_sap, clave_remoto, clave_sap, asignado_1, asignado_2, asignado_3)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$usuario, $servidor, $tipo_conexion, $usuario_sap, $clave_remoto, $clave_sap, $asignado_1, $asignado_2, $asignado_3]);
            $id = (string)$pdo->lastInsertId();
        } else {
            // ACTUALIZAR REGISTRO EXISTENTE
            $sql = "UPDATE remotos
                    SET usuario=?, servidor=?, tipo_conexion=?, usuario_sap=?, clave_remoto=?, clave_sap=?, asignado_1=?, asignado_2=?, asignado_3 = CASE WHEN ? = '' THEN asignado_3 ELSE ? END
                    WHERE id=?";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$usuario, $servidor, $tipo_conexion, $usuario_sap, $clave_remoto, $clave_sap, $asignado_1, $asignado_2, $asignado_3, $asignado_3, $id]);
        }


        // Sincroniza la credencial con el maestro usando los mismos campos del Excel.
        sincronizarMaestroRemoto($pdo, [
            'usuario' => $usuario,
            'servidor' => $servidor,
            'tipo_conexion' => $tipo_conexion,
            'clave_remoto' => $clave_remoto,
            'asignado_1' => $asignado_1,
            'asignado_2' => $asignado_2,
            'asignado_3' => $asignado_3,
        ], $escritorio_remoto_id);

        /*
            Si no se eligió usuario con el buscador, intenta encontrarlo por el nombre asignado
            del registro que se está editando. Esto hace que cambios hechos en Remotos
            se reflejen también en Usuarios y Mapa Relacional.
        */
        if (!$usuarioAsignado && trim((string)$asignado_1) !== '') {
            try {
                $stmtUserByName = $pdo->query("
                    SELECT rut, dv, nombre, sucursal, area, cargo, correo
                    FROM usuarios
                    WHERE " . esUsuarioActivoWhere() . "
                ");
                $nombreAsignadoKey = normalizarTexto($asignado_1);
                while ($uTmp = $stmtUserByName->fetch(PDO::FETCH_ASSOC)) {
                    if ($nombreAsignadoKey !== '' && normalizarTexto($uTmp['nombre'] ?? '') === $nombreAsignadoKey) {
                        $usuarioAsignado = $uTmp;
                        break;
                    }
                }
            } catch (PDOException $e) {
                $usuarioAsignado = null;
            }
        }

        /*
            Sincronización global:
            - Si se cambió la clave/IP de una credencial compartida, todos los usuarios que
              usen ese usuario_remoto + servidor quedan actualizados.
            - Si el registro tiene un usuario asignado, también actualiza ese usuario por RUT.
            SAP se mantiene separado.
        */
        try {
            $rutsActualizar = [];

            if ($usuarioAsignado && trim((string)($usuarioAsignado['rut'] ?? '')) !== '') {
                $rutsActualizar[] = normalizarRut($usuarioAsignado['rut']);
            }

            $usuarioAnterior = trim((string)($remotoAnterior['usuario'] ?? $usuario));
            $servidorAnterior = trim((string)($remotoAnterior['servidor'] ?? $servidor));

            if ($usuarioAnterior !== '' && $servidorAnterior !== '') {
                $stmtUsuariosMismaCred = $pdo->prepare("
                    SELECT rut
                    FROM usuarios
                    WHERE TRIM(COALESCE(usuario_remoto, '')) = ?
                      AND TRIM(COALESCE(servidor, '')) = ?
                      AND " . esUsuarioActivoWhere() . "
                ");
                $stmtUsuariosMismaCred->execute([$usuarioAnterior, $servidorAnterior]);
                while ($rutTmp = $stmtUsuariosMismaCred->fetchColumn()) {
                    $rutTmp = normalizarRut($rutTmp);
                    if ($rutTmp !== '') $rutsActualizar[] = $rutTmp;
                }
            }

            if (trim((string)$asignado_1) !== '') {
                $stmtUsuariosNombre = $pdo->query("
                    SELECT rut, nombre
                    FROM usuarios
                    WHERE " . esUsuarioActivoWhere() . "
                ");
                $nombreAsignadoKey = normalizarTexto($asignado_1);
                while ($uNom = $stmtUsuariosNombre->fetch(PDO::FETCH_ASSOC)) {
                    if ($nombreAsignadoKey !== '' && normalizarTexto($uNom['nombre'] ?? '') === $nombreAsignadoKey) {
                        $rutTmp = normalizarRut($uNom['rut'] ?? '');
                        if ($rutTmp !== '') $rutsActualizar[] = $rutTmp;
                    }
                }
            }

            $rutsActualizar = array_values(array_unique(array_filter($rutsActualizar)));

            if (!empty($rutsActualizar)) {
                $stmtUpdUser = $pdo->prepare("
                    UPDATE usuarios
                    SET
                        usuario_remoto = ?,
                        servidor = ?,
                        clave_remoto = ?,
                        usuario_sap = ?,
                        clave_sap = ?
                    WHERE rut = ?
                ");

                foreach ($rutsActualizar as $rutAct) {
                    $stmtUpdUser->execute([
                        $usuario,
                        $servidor,
                        $clave_remoto,
                        $usuario_sap,
                        $clave_sap,
                        $rutAct
                    ]);
                }
            }
        } catch (PDOException $e) {
            // Si el esquema cambia, no bloquea el guardado del remoto.
        }

        /*
            Compatibilidad con lógica anterior: mantiene el update directo si hay usuario elegido.
        */
        if (false && $usuarioAsignado) {
            try {
                $stmtUpdUser = $pdo->prepare("
                    UPDATE usuarios
                    SET
                        usuario_remoto = ?,
                        servidor = ?,
                        clave_remoto = ?
                    WHERE rut = ?
                ");
                $stmtUpdUser->execute([
                    $usuario,
                    $servidor,
                    $clave_remoto,
                    $usuarioAsignado['rut']
                ]);
            } catch (PDOException $e) {
                // Si el esquema cambia, no bloquea el guardado del remoto.
            }
        }
        /*
            IMPORTANTE:
            No se actualiza escritorios_remotos como asignación única.

            Motivo:
            Existen credenciales compartidas, por ejemplo RH01/TS1, que pueden
            usarse por varios usuarios. Si aquí escribimos rut_usuario o cambiamos
            el estado, la credencial se "consume" y después desaparece para otros.

            La asignación real se guarda en:
            - usuarios.usuario_remoto / usuarios.servidor / usuarios.clave_remoto
            - remotos.asignado_1 / asignado_2 / asignado_3

            Así 2, 3 o más usuarios pueden usar el mismo usuario remoto sin pisarse.
        */


        /* La clave es de la CUENTA: si otra gente entra con la misma cuenta RDP, le
           queda igual a todos. El servidor y la IP NO se copian a propósito: la misma
           cuenta puede estar en terminal servers distintos y cada persona entra por el
           suyo (Talca03 la usan tres personas en TS2, TS3 y TS4). */
        sincronizarClaveRemota($pdo, $usuario, $clave_remoto, $servidor, $asignado_3, $asignado_1);
        sincronizarCuentaSap($pdo, $usuario_sap, $clave_sap);

        $pdo->commit();
        header("Location: remotos.php?ok=guardado");
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $e->getMessage();
    }
}


// QUITAR SOLO UN USUARIO DE UNA CREDENCIAL COMPARTIDA
if (isset($_GET['unassign'])) {
    bloquearSiNoAdmin();
    $unassignId = trim((string)$_GET['unassign']);

    try {
        $stmtAsignacion = $pdo->prepare("SELECT * FROM remotos WHERE id = ? LIMIT 1");
        $stmtAsignacion->execute([$unassignId]);
        $asignacion = $stmtAsignacion->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($asignacion) {
            $usuarioRemotoQuitar = trim((string)($asignacion['usuario'] ?? ''));
            $servidorQuitar = trim((string)($asignacion['servidor'] ?? ''));
            $claveQuitar = trim((string)($asignacion['clave_remoto'] ?? ''));
            $nombreQuitar = normalizarTexto($asignacion['asignado_1'] ?? '');
            $sucursalQuitar = normalizarTexto($asignacion['asignado_2'] ?? '');

            // Limpia la asignación en usuarios solo para el usuario que se está quitando.
            if ($nombreQuitar !== '') {
                $stmtUsuariosQuitar = $pdo->query("
                    SELECT rut, nombre, sucursal, usuario_remoto, servidor, clave_remoto
                    FROM usuarios
                    WHERE " . esUsuarioActivoWhere() . "
                ");

                $stmtLimpiarUsuario = $pdo->prepare("
                    UPDATE usuarios
                    SET usuario_remoto = NULL,
                        servidor = NULL,
                        clave_remoto = NULL
                    WHERE rut = ?
                ");

                while ($uQ = $stmtUsuariosQuitar->fetch(PDO::FETCH_ASSOC)) {
                    $mismoNombre = normalizarTexto($uQ['nombre'] ?? '') === $nombreQuitar;
                    $mismaSucursal = ($sucursalQuitar === '' || normalizarTexto($uQ['sucursal'] ?? '') === $sucursalQuitar);
                    $mismaCredencial = trim((string)($uQ['usuario_remoto'] ?? '')) === $usuarioRemotoQuitar
                        && trim((string)($uQ['servidor'] ?? '')) === $servidorQuitar
                        && ($claveQuitar === '' || trim((string)($uQ['clave_remoto'] ?? '')) === $claveQuitar);

                    if ($mismoNombre && $mismaSucursal && $mismaCredencial) {
                        $stmtLimpiarUsuario->execute([$uQ['rut']]);
                    }
                }
            }

            /*
               Qué se hace con la fila depende de si la credencial la usa alguien más.

               - La usan otros: esta fila era "esta credencial entregada a esta
                 persona", así que se borra. La credencial sigue viva en las filas
                 de los demás y no queda una fila vacía repetida en el maestro.
               - Era la única persona: la fila se conserva sin asignado. Así el
                 remoto no desaparece del maestro y queda disponible para
                 entregárselo a otro, con su sucursal, usuario, clave, servidor e IP.

               Se comparan los cuatro campos que forman la credencial (los mismos
               que agrupa la ficha), para no borrar una fila creyendo que la
               credencial sobrevive en otra que en realidad tiene otra clave o IP.
            */
            $stmtOtrosUsos = $pdo->prepare("
                SELECT COUNT(*)
                FROM remotos
                WHERE id <> ?
                  AND TRIM(COALESCE(usuario, '')) = ?
                  AND TRIM(COALESCE(servidor, '')) = ?
                  AND TRIM(COALESCE(clave_remoto, '')) = ?
                  AND TRIM(COALESCE(asignado_3, '')) = ?
                  AND TRIM(COALESCE(asignado_1, '')) <> ''
            ");
            $stmtOtrosUsos->execute([
                $unassignId,
                $usuarioRemotoQuitar,
                $servidorQuitar,
                $claveQuitar,
                trim((string)($asignacion['asignado_3'] ?? '')),
            ]);
            $laUsanOtros = (int)$stmtOtrosUsos->fetchColumn() > 0;

            if ($laUsanOtros) {
                $pdo->prepare("DELETE FROM remotos WHERE id = ?")->execute([$unassignId]);
                $resultadoQuitar = 'quitado_compartido';
            } else {
                $pdo->prepare("
                    UPDATE remotos
                    SET asignado_1 = '',
                        tipo_conexion = '',
                        usuario_sap = '',
                        clave_sap = ''
                    WHERE id = ?
                ")->execute([$unassignId]);
                $resultadoQuitar = 'quitado';
            }
        }

        header("Location: remotos.php?ok=" . ($resultadoQuitar ?? 'quitado'));
        exit;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

// ELIMINAR REGISTRO
if (isset($_GET['delete'])) {
    bloquearSiNoAdmin();
    $pdo->prepare("DELETE FROM remotos WHERE id = ?")->execute([$_GET['delete']]);
    header("Location: remotos.php?ok=eliminado");
    exit;
}

if (isset($_GET['ok'])) {
    if ($_GET['ok'] === 'guardado') $mensaje = 'Registro guardado correctamente.';
    if ($_GET['ok'] === 'eliminado') $mensaje = 'Registro eliminado correctamente.';
    if ($_GET['ok'] === 'quitado') $mensaje = 'Listo: se le quitó el remoto a esa persona. La credencial no se borró, quedó disponible para entregarla a otra.';
    if ($_GET['ok'] === 'quitado_compartido') $mensaje = 'Listo: se le quitó el remoto a esa persona. La credencial sigue igual para las demás que la usan.';
}

// OBTENER DATOS PARA LA TABLA
$remotos = $pdo->query("SELECT * FROM remotos ORDER BY usuario ASC")->fetchAll(PDO::FETCH_ASSOC);

$remotos_libres = [];
try {
    /*
        Selector de credenciales disponibles:
        - libre: cuenta sin usuario fijo.
        - activo: cuenta que ya puede estar usada por alguien, pero también puede ser compartida.
        Se excluyen sin_match, duplicado y revisar para no ofrecer cuentas dudosas.
    */
    $stmtLibres = $pdo->query("
        SELECT id, rut_usuario, nombre_usuario, nombre_normalizado, sucursal, cargo, usuario_remoto, clave_remoto, servidor, ip_servidor, estado, observacion
        FROM escritorios_remotos
        WHERE TRIM(COALESCE(usuario_remoto, '')) <> ''
          AND LOWER(TRIM(COALESCE(estado, ''))) IN ('libre', 'activo')
        ORDER BY sucursal ASC, usuario_remoto ASC, nombre_usuario ASC
    ");
    $remotos_libres = $stmtLibres->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $remotos_libres = [];
}


$total_remotos_catalogo = 0;
$total_remotos_libres = 0;
try {
    // Total real de credenciales/remotos cargados en el catálogo principal.
    $total_remotos_catalogo = (int)$pdo->query("SELECT COUNT(*) FROM escritorios_remotos")->fetchColumn();
    $stmtTotalLibres = $pdo->query("SELECT COUNT(*) FROM escritorios_remotos WHERE LOWER(TRIM(COALESCE(estado, ''))) = 'libre'");
    $total_remotos_libres = (int)$stmtTotalLibres->fetchColumn();
} catch (PDOException $e) {
    $total_remotos_catalogo = count($remotos_libres);
    $total_remotos_libres = 0;
}

$usuarios_activos = [];
try {
    $stmtUsuarios = $pdo->query("
        SELECT rut, dv, nombre, correo, sucursal, area, cargo
        FROM usuarios
        WHERE " . esUsuarioActivoWhere() . "
        ORDER BY nombre ASC
    ");
    $usuarios_activos = $stmtUsuarios->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $usuarios_activos = [];
}

$pagina_actual = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Soporte IT - Usuarios Terminal Server</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="css/estilos.css">
    <style>
        :root {
            --black:#111;
            --yellow:#ffc107;
            --cyan:#17a2b8;
            --red:#dc3545;
            --green:#28a745;
            --gray-bg:#f1f3f6;
            --muted:#666;
            --border:#111;
            --soft:#fff;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--gray-bg);
            color: #111;
            font-family: Arial, Helvetica, sans-serif;
            overflow: hidden;
        }

        .main-content {
            height: 100vh;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            background: var(--gray-bg);
        }

        .topbar {
            height: 72px;
            background: #fff;
            border-bottom: 1px solid #ddd;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 18px;
            padding: 0 30px;
            flex: 0 0 auto;
        }

        .topbar h1 {
            margin: 0;
            font-size: 21px;
            font-weight: 900;
            text-transform: uppercase;
        }

        .topbar p {
            margin: 4px 0 0 0;
            font-size: 13px;
            color: #555;
            font-weight: 600;
        }

        .top-actions-remotos {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 12px;
            min-width: 520px;
        }

        .top-pill {
            height: 40px;
            padding: 0 18px;
            border-radius: 999px;
            border: none;
            font-weight: 900;
            text-transform: uppercase;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            text-decoration: none;
            cursor: default;
            font-size: 12px;
            white-space: nowrap;
        }

        .top-pill.black {
            background: #111;
            color: var(--yellow);
            border: 1px solid var(--yellow);
        }

        .search-box {
            position: relative;
            width: min(520px, 42vw);
        }

        .search-box input {
            width: 100%;
            height: 44px;
            border-radius: 999px;
            border: 1px solid #d6d6d6;
            background: #fff;
            color: #111;
            padding: 0 18px 0 44px;
            font-weight: 800;
            outline: none;
        }

        .search-box input:focus {
            border-color: var(--yellow);
            box-shadow: 0 0 0 3px rgba(255,193,7,.12);
        }

        .search-box i {
            position: absolute;
            left: 16px;
            top: 50%;
            transform: translateY(-50%);
            color: #888;
            font-size: 17px;
        }

        #results {
            position: absolute;
            top: 50px;
            left: 0;
            right: 0;
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 10px 30px rgba(0,0,0,.18);
            z-index: 1000;
            display: none;
            max-height: 300px;
            overflow-y: auto;
            border: 1px solid #e2e2e2;
        }

        .item {
            padding: 10px 15px;
            border-bottom: 1px solid #eee;
            cursor: pointer;
            color: #333;
            display: flex;
            justify-content: space-between;
            gap: 10px;
            font-size: 13px;
        }

        .item:hover {
            background: #f6f7f9;
        }

        .page-content {
            height: calc(100vh - 72px);
            overflow: hidden;
            padding: 26px 30px 18px 30px;
            display: flex;
            gap: 24px;
            align-items: stretch;
            min-width: 0;
        }

        .form-column,
        .table-column {
            min-height: 0;
            height: 100%;
        }

        .form-column {
            flex: 0 0 460px;
            width: 460px;
            max-width: 460px;
            min-width: 460px;
            overflow-y: auto;
            overflow-x: hidden;
            padding-right: 8px;
        }

        .table-column {
            flex: 1 1 auto;
            min-width: 0;
            overflow-y: auto;
            overflow-x: hidden;
            padding-right: 8px;
        }

        .box {
            background: #fff;
            border-radius: 12px;
            border-top: 5px solid #111;
            padding: 20px;
            box-shadow: 0 4px 14px rgba(0,0,0,.05);
            margin-bottom: 14px;
        }

        .box-title {
            font-size: 18px;
            font-weight: 900;
            margin-bottom: 15px;
            border-bottom: 1px solid #e6e6e6;
            padding-bottom: 10px;
            color: #111;
            text-transform: uppercase;
        }

        .box-title-row {
            display:flex;
            align-items:center;
            justify-content:space-between;
            gap:12px;
            border-bottom:1px solid #e6e6e6;
            padding-bottom:10px;
            margin-bottom:14px;
        }
        .box-title-row .box-title {
            margin:0 !important;
            border-bottom:none !important;
            padding-bottom:0 !important;
            line-height:1.2;
        }
        .btn-new-crud {
            height:34px;
            min-width:92px;
            padding:0 14px;
            border:none;
            border-radius:999px;
            background:#111;
            color:#ffc107;
            border:1px solid #ffc107;
            font-size:11px;
            font-weight:900;
            text-transform:uppercase;
            display:inline-flex;
            align-items:center;
            justify-content:center;
            gap:6px;
            cursor:pointer;
            box-shadow:0 3px 8px rgba(0,0,0,.08);
            white-space:nowrap;
        }
        .btn-new-crud:hover {
            background:#ffc107;
            color:#111;
        }

        .box-title i {
            color: var(--yellow) !important;
        }

        .alert-ok,
        .alert-error {
            padding: 12px 14px;
            border-radius: 10px;
            font-weight: 900;
            margin-bottom: 14px;
            font-size: 13px;
        }

        .alert-ok {
            background:#e8fff0;
            color:#0b6b2b;
            border-left:5px solid #28a745;
        }

        .alert-error {
            background:#fff1f1;
            color:#a10000;
            border-left:5px solid #dc3545;
        }

        .section-header {
            font-size: 11px;
            font-weight: 900;
            text-transform: uppercase;
            color: #111;
            background: #f8f9fa;
            padding: 9px 10px;
            margin: 15px 0 10px;
            border-left: 4px solid var(--yellow);
        }

        .section-header.free {
            color:#111;
            background:#fff8df;
            border-left-color:var(--yellow);
        }

        .form-group {
            margin-bottom: 12px;
        }

        .form-group label {
            display: block;
            font-size: 11px;
            font-weight: 900;
            color: #555;
            margin-bottom: 6px;
            text-transform: uppercase;
            letter-spacing: .3px;
        }

        .form-control {
            width: 100%;
            height: 40px;
            border: 1px solid #d0d0d0;
            border-radius: 8px;
            padding: 0 11px;
            font-size: 12px;
            font-weight: 800;
            outline: none;
            background:#fff;
        }

        .form-control:focus {
            border-color: var(--yellow);
            box-shadow: 0 0 0 3px rgba(255,193,7,.12);
        }

        .form-help {
            color:#777;
            font-size:11px;
            margin-top:5px;
            line-height:1.35;
            font-weight: 700;
        }

        .remote-free-card {
            display:none;
            background:#fffaf0;
            border:1px solid #ffe2a4;
            border-left:5px solid var(--yellow);
            border-radius:10px;
            padding:10px;
            margin-bottom:10px;
            font-size:12px;
        }

        .remote-free-card b {
            color:#111;
        }

        .remote-free-card .line {
            margin-top:3px;
            color:#555;
            font-weight:700;
        }

        .search-list-container {
            margin-bottom: 14px;
            position: relative;
        }

        .search-list-container i {
            position: absolute;
            left: 15px;
            top: 50%;
            transform: translateY(-50%);
            color: #888;
        }

        .search-list-input {
            width: 100%;
            height: 44px;
            border-radius: 999px;
            border: 1px solid #d6d6d6;
            padding: 0 18px 0 42px;
            font-size: 13px;
            font-weight: 800;
            outline: none;
            background: #fff;
        }

        .search-list-input:focus {
            border-color: var(--yellow);
            box-shadow: 0 0 0 3px rgba(255,193,7,.12);
        }

        table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0 8px;
            table-layout: fixed;
        }

        #remTable {
            width: 100%;
            table-layout: fixed;
        }

        #remTable th:nth-child(1), #remTable td:nth-child(1) { width: 12%; }
        #remTable th:nth-child(2), #remTable td:nth-child(2) { width: 18%; }
        #remTable th:nth-child(3), #remTable td:nth-child(3) { width: 14%; }
        #remTable th:nth-child(4), #remTable td:nth-child(4) { width: 14%; }
        #remTable th:nth-child(5), #remTable td:nth-child(5) { width: 14%; }
        #remTable th:nth-child(6), #remTable td:nth-child(6) { width: 9%; }
        #remTable th:nth-child(7), #remTable td:nth-child(7) { width: 19%; }

        #remTable td,
        #remTable th {
            overflow-wrap: anywhere;
            word-break: normal;
        }

        #remTable td:nth-child(3),
        #remTable td:nth-child(4) {
            font-size: 11.5px;
        }

        .form-column .box-title {
            line-height: 1.2;
        }

        .form-column .form-help {
            max-width: 100%;
        }

        th {
            position: sticky;
            top: 0;
            z-index: 10;
            background: var(--gray-bg);
            padding: 7px 10px;
            text-align: left;
            font-size: 11px;
            text-transform: uppercase;
            color: #555;
            font-weight: 900;
            border-bottom: 2px solid #111;
        }

        td {
            padding: 10px;
            background: #fff;
            border-top: 2px solid #111;
            border-bottom: 2px solid #111;
            font-size: 12px;
            vertical-align: middle;
        }

        tbody tr td:first-child {
            border-left: 2px solid #111;
            border-radius: 10px 0 0 10px;
        }

        tbody tr td:last-child {
            border-right: 2px solid #111;
            border-radius: 0 10px 10px 0;
        }

        tbody tr:hover td {
            background: #f8fbfc;
        }

        .btn-save {
            background: var(--yellow);
            color: #111;
            border: none;
            height: 46px;
            width: 100%;
            font-weight: 900;
            cursor: pointer;
            border-radius: 8px;
            margin-top: 15px;
            text-transform: uppercase;
        }

        .btn-save:hover {
            filter: brightness(.96);
        }

        .btn-secondary {
            background:#111;
            color:#fff;
            margin-top:8px;
        }


        .btn-danger-crud {
            background: var(--red);
            color: #fff;
            margin-top: 8px;
        }

        #remTable tbody tr {
            cursor: pointer;
        }

        #remTable tbody tr.row-selected td {
            background: #fff8dd !important;
            border-top-color: #ffc107 !important;
            border-bottom-color: #ffc107 !important;
        }

        #remTable tbody tr.row-selected td:first-child {
            border-left-color: #ffc107 !important;
        }

        #remTable tbody tr.row-selected td:last-child {
            border-right-color: #ffc107 !important;
        }

        .btn-action {
            color: #666;
            margin: 0 5px;
            text-decoration: none;
            cursor: pointer;
            transition: 0.2s;
        }

        .btn-action:hover {
            color: var(--yellow);
        }

        .badge-status {
            padding: 4px 7px;
            border-radius: 5px;
            font-size: 10px;
            font-weight: 900;
            color: #fff;
            background: #605ca8;
            display:inline-block;
        }

        .badge-free {
            background:#111;
            color:#ffc107;
            padding:4px 7px;
            border-radius:5px;
            font-size:10px;
            font-weight:900;
            display:inline-block;
            margin-left:5px;
        }

        .small-muted {
            color:#777;
            font-size:11px;
            display:block;
            margin-top:3px;
            font-weight: 700;
        }



        .form-grid-2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
        }

        .user-picker-results {
            display: none;
            margin-top: 8px;
            border: 1px solid #e2e2e2;
            border-radius: 10px;
            background: #fff;
            max-height: 230px;
            overflow-y: auto;
            box-shadow: 0 8px 18px rgba(0,0,0,.08);
        }

        .user-picker-item {
            padding: 10px 12px;
            border-bottom: 1px solid #eee;
            cursor: pointer;
        }

        .user-picker-item:last-child { border-bottom: none; }
        .user-picker-item:hover { background: #fff8df; }
        .user-picker-item b { display: block; font-size: 12px; color: #111; }
        .user-picker-item span { display: block; margin-top: 2px; font-size: 11px; color: #666; font-weight: 700; }

        .selected-user-card {
            margin-top: 8px;
            padding: 9px 10px;
            border-radius: 10px;
            border-left: 5px solid var(--cyan);
            background: #f0fbfd;
            font-size: 12px;
            font-weight: 800;
            line-height: 1.35;
        }

        .selected-user-card button {
            margin-top: 7px;
            border: none;
            background: #111;
            color: #fff;
            height: 26px;
            border-radius: 6px;
            padding: 0 10px;
            font-size: 10px;
            font-weight: 900;
            text-transform: uppercase;
            cursor: pointer;
        }


        .assigned-users-box {
            display: none;
            margin-top: 10px;
            padding: 10px;
            border-radius: 10px;
            background: #f8f9fa;
            border-left: 4px solid var(--yellow);
        }

        .assigned-users-title {
            font-size: 11px;
            font-weight: 900;
            text-transform: uppercase;
            color: #111;
            margin-bottom: 8px;
        }

        .assigned-users-list {
            display: flex;
            flex-direction: column;
            gap: 7px;
        }

        .assigned-user-chip {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            padding: 8px 10px;
            border: 1px solid #e2e2e2;
            border-radius: 9px;
            background: #fff;
            font-size: 12px;
            font-weight: 900;
        }

        .assigned-user-chip .meta {
            display: block;
            margin-top: 2px;
            color: #666;
            font-size: 10.5px;
            font-weight: 700;
        }

        .assigned-user-chip .remove-user {
            border: none;
            width: 24px;
            height: 24px;
            border-radius: 50%;
            background: var(--red);
            color: #fff;
            font-weight: 900;
            cursor: pointer;
            line-height: 24px;
            text-align: center;
            flex: 0 0 auto;
        }

        .assigned-user-chip.pending {
            background: #fff8dd;
            border-color: #ffc107;
        }



        /* =========================================================
           MODALES TIPO USUARIOS.PHP
           Mantiene los confirmaciones ocultas hasta presionar Guardar/Eliminar.
           ========================================================= */
        .modal-center {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,.58);
            z-index: 99999;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .modal-box {
            width: min(460px, 95vw);
            background: #fff;
            border-radius: 18px;
            border-top: 7px solid var(--yellow);
            box-shadow: 0 18px 50px rgba(0,0,0,.35);
            padding: 28px;
            text-align: center;
        }

        .modal-box.danger {
            border-top-color: var(--red);
        }

        .modal-box h2 {
            margin: 0 0 8px 0;
            font-size: 22px;
            font-weight: 900;
            color: #111;
        }

        .modal-box p {
            margin: 0 auto 16px auto;
            color: #555;
            max-width: 380px;
            line-height: 1.35;
            font-size: 14px;
            font-weight: 500;
        }

        .modal-info {
            background: #f5f6f8;
            border: 1px solid #e2e2e2;
            border-radius: 12px;
            padding: 12px;
            font-weight: 900;
            margin-bottom: 18px;
            line-height: 1.3;
            color: #111;
        }

        .modal-actions {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
        }

        .modal-actions button,
        .modal-actions a {
            height: 44px;
            border-radius: 9px;
            border: none;
            font-weight: 900;
            text-transform: uppercase;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 12px;
        }

        .modal-cancel {
            background: #111;
            color: #fff;
        }

        .modal-confirm {
            background: var(--yellow);
            color: #111;
        }

        .modal-delete {
            background: var(--red);
            color: #fff;
        }

        @media (max-width: 1200px) {
            body {
                overflow: auto;
                height: auto;
            }

            .main-content {
                min-height: 100vh;
                height: auto;
            }

            .topbar {
                height: auto;
                min-height: 72px;
                padding: 16px;
                flex-direction: column;
                align-items: flex-start;
            }

            .top-actions-remotos {
                min-width: 0;
                width: 100%;
                justify-content: flex-start;
                flex-wrap: wrap;
            }

            .search-box {
                width: 100%;
            }

            .page-content {
                flex-direction: column;
                height: auto;
                overflow: visible;
                padding: 16px;
            }

            .form-column,
            .table-column {
                flex: 1 1 auto;
                width: 100%;
                max-width: none;
                min-width: 0;
                height: auto;
                overflow: visible;
            }

            .table-column {
                overflow-x: auto;
            }

            table {
                min-width: 1000px;
            }
        }


        /* Vista solo lectura para usuarios soporte: oculta CRUD y deja solo listado */
        body.solo-lectura-remotos .page-content {
            display: block !important;
            height: calc(100vh - 72px) !important;
            overflow-y: auto !important;
            padding: 26px 30px 18px 30px !important;
        }
        body.solo-lectura-remotos .table-column {
            width: 100% !important;
            height: 100% !important;
            max-width: none !important;
            overflow-y: auto !important;
            overflow-x: hidden !important;
            padding-right: 8px !important;
        }
        body.solo-lectura-remotos #remTable tbody tr {
            cursor: default !important;
        }
        body.solo-lectura-remotos #remTable tbody tr:hover td {
            background: #fff !important;
        }


/* =========================================================
   LA GRILLA
   Un dato por celda, una línea por celda, filas del alto de una línea: el mismo
   diseño de usuarios.php, equipos.php e impresoras.php. Va al final de la hoja a
   propósito, que arriba hay reglas con !important.
   ========================================================= */
#remTable {
    border-collapse: collapse !important;
    border-spacing: 0 !important;
    table-layout: fixed !important;
    width: 100% !important;
    min-width: 1080px !important;
    font-size: 12px !important;
}

/* Cabecera fija: al bajar por los 240 remotos se sigue viendo qué es cada
   columna. Va pegada en el thead y no solo en cada th: acá, con las reglas que
   ya traía la tabla, el sticky por celda no tomaba. */
#remTable thead {
    position: sticky !important;
    top: 0 !important;
    z-index: 6 !important;
}
#remTable thead th {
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

#remTable tbody tr {
    background: #fff !important;
    transform: none !important;
    box-shadow: none !important;
}
#remTable tbody tr:nth-child(even) { background: #fafbfc !important; }
#remTable tbody tr:hover td { background: #fff8e1 !important; }
body.modo-admin #remTable tbody tr { cursor: pointer !important; }

#remTable tbody td {
    height: 26px !important;
    padding: 3px 8px !important;
    border: 1px solid #e9edf2 !important;
    border-radius: 0 !important;
    vertical-align: middle !important;
    font-size: 12px !important;
    font-weight: 700 !important;
    color: #111 !important;
    white-space: nowrap !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
    line-height: 1.2 !important;
    text-align: left !important;
}
#remTable tbody td b { font-weight: 900 !important; font-size: 12px !important; }
#remTable .mono { font-family: Consolas, monospace !important; font-weight: 800 !important; font-size: 11px !important; }
#remTable .vacio { color: #c4cad1 !important; font-weight: 700 !important; }
#remTable .icono-extra { margin-left: 5px !important; color: #9aa3ad !important; font-size: 10px !important; }
#remTable .td-usuario { color: #111 !important; font-weight: 900 !important; }

/* Columnas angostas, en píxeles. */
#remTable thead th.col-num      { width: 40px !important; }
#remTable thead th.col-clave    { width: 118px !important; }
#remTable thead th.col-servidor { width: 84px !important; }

/* Solo el cuerpo: en la cabecera el "#" queda blanco como los otros rótulos. */
#remTable tbody .col-num {
    text-align: right !important;
    color: #9aa3ad !important;
    font-weight: 700 !important;
    background: #f4f6f8 !important;
}
#remTable tbody tr:hover .col-num { background: #f3e7c0 !important; }

/* La fila que se está editando queda marcada. */
#remTable tbody tr.fila-en-maestro td,
#remTable tbody tr.row-selected td {
    background: #fff8e1 !important;
    box-shadow: inset 0 0 0 1px var(--yellow, #ffc107);
}

/* La caja del listado toma el alto de la pantalla y lo que se desplaza es la
   tabla: así la cabecera negra se queda pegada arriba y la caja no se estira
   6.000 px hacia abajo. */
.table-column {
    overflow: hidden !important;
    min-width: 0 !important;
}
.table-column > .box {
    display: flex !important;
    flex-direction: column !important;
    height: 100% !important;
    min-height: 0 !important;
    min-width: 0 !important;
    overflow: hidden !important;
    margin-bottom: 0 !important;
}
.table-column > .box > .box-title,
.table-column > .box > .search-list-container { flex: 0 0 auto !important; }
.rem-list-scroll {
    flex: 1 1 auto !important;
    min-height: 0 !important;
    overflow-y: auto !important;
    overflow-x: auto !important;
    padding-bottom: 8px !important;
    scrollbar-gutter: stable !important;
}


/* =========================================================
   EL MAESTRO, FIJO Y A LA ALTURA DEL LISTADO
   Misma idea que en las otras secciones: la columna toma el alto de la pantalla,
   los campos se desplazan dentro y los botones quedan pegados abajo.
   ========================================================= */
.page-content { padding: 16px 16px 14px !important; gap: 16px !important; }
.form-column {
    flex: 0 0 360px !important;
    width: 360px !important;
    max-width: 360px !important;
    min-width: 360px !important;
    overflow: hidden !important;
    padding-right: 0 !important;
}
.form-column > .box {
    display: flex !important;
    flex-direction: column !important;
    max-height: 100% !important;
    min-height: 0 !important;
    overflow: hidden !important;
    margin-bottom: 0 !important;
}
.form-column .box-title-row { flex: 0 0 auto !important; }
#formRemoto {
    flex: 1 1 auto !important;
    min-height: 0 !important;
    overflow-y: auto !important;
    padding-right: 4px !important;
}
.maestro-sub {
    display: block;
    margin-top: 4px;
    font-size: 11px;
    font-weight: 800;
    text-transform: none;
    letter-spacing: 0;
    color: #666;
    line-height: 1.3;
}

/* Los tres botones en una línea, repartiéndose el ancho, pegados al pie. Con
   flex y no con grilla: cuando Eliminar está oculto los otros dos ocupan todo. */
.crud-actions-remoto {
    position: sticky !important;
    bottom: 0 !important;
    background: #fff !important;
    display: flex !important;
    flex-wrap: nowrap !important;
    align-items: center !important;
    gap: 7px !important;
    padding-top: 10px !important;
    padding-bottom: 4px !important;
    margin-top: 6px !important;
    border-top: 1px solid #e5e7eb !important;
}
/* Ojo: acá no se toca el display. Eliminar se muestra y se esconde por estilo en
   línea desde el JS, y un display con !important se lo pasa por encima dejándolo
   visible sin remoto cargado. */
.crud-actions-remoto .btn-save {
    flex: 1 1 0 !important;
    min-width: 0 !important;
    width: auto !important;
    margin: 0 !important;
    height: 40px !important;
    padding: 0 6px !important;
    font-size: 11px !important;
    letter-spacing: 0 !important;
    white-space: nowrap !important;
    overflow: hidden !important;
    gap: 6px !important;
}

@media (max-width: 1500px) {
    .form-column {
        flex: 0 0 330px !important;
        width: 330px !important;
        max-width: 330px !important;
        min-width: 330px !important;
    }
}

/* =========================================================
   LA FICHA DEL REMOTO
   Lo mismo que en usuarios, equipos e impresoras: el maestro fijo de la izquierda
   ya no se muestra y al apretar una fila entra este panel por la derecha con los
   datos de esa credencial. El formulario sigue en la página, escondido, porque de
   ahí salen el borrado y el aviso de guardado.
   ========================================================= */
.page-content .form-column { display: none !important; }
.page-content { height: 100vh !important; }
.page-content .table-column { flex: 1 1 auto !important; width: 100% !important; max-width: none !important; min-width: 0 !important; }

/* El título del listado, con el contador y el botón de crear en la misma línea. */
.table-column .box-title {
    display: flex !important;
    align-items: center !important;
    gap: 10px !important;
    flex-wrap: wrap !important;
}
.rem-titulo-acciones { margin-left: auto; display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.btn-nuevo-remoto {
    flex: 0 0 auto;
    height: 36px;
    border: 1px solid #111;
    border-radius: 8px;
    background: #111;
    color: var(--yellow, #ffc107);
    font-family: inherit;
    font-size: 11.5px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .3px;
    padding: 0 15px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    white-space: nowrap;
}
.btn-nuevo-remoto:hover { background: var(--yellow, #ffc107); color: #111; }

.panel-remoto {
    position: fixed;
    top: 0;
    right: 0;
    bottom: 0;
    width: min(800px, 60vw);
    background: #f3f5f8;
    border-left: 1px solid #d7dde5;
    box-shadow: -18px 0 40px rgba(0,0,0,.18);
    z-index: 1400;
    display: none;
    flex-direction: column;
}
.panel-remoto.abierto { display: flex; }

.panel-rem-head {
    flex: 0 0 auto;
    background: #111;
    border-bottom: 3px solid var(--yellow, #ffc107);
    padding: 14px 18px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}
.panel-rem-quien { display: flex; align-items: center; gap: 13px; min-width: 0; }
.panel-rem-icono {
    flex: 0 0 auto;
    width: 46px;
    height: 46px;
    border-radius: 999px;
    background: var(--yellow, #ffc107);
    color: #111;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 18px;
}
.panel-rem-head h2 {
    margin: 0;
    font-size: 18px;
    font-weight: 900;
    color: #fff;
    line-height: 1.15;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.panel-rem-head .sub {
    display: block;
    margin-top: 3px;
    font-size: 11px;
    font-weight: 800;
    color: #cbd5e1;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.rem-accion-cabecera {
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
.rem-accion-cabecera:hover:not(:disabled) { color: #fff; text-decoration: underline; }
.rem-accion-cabecera:disabled { color: #6b7280; cursor: default; }

.panel-rem-cerrar {
    background: none;
    border: 0;
    color: #fff;
    font-size: 30px;
    line-height: 1;
    cursor: pointer;
    padding: 0 4px;
}
.panel-rem-cerrar:hover { color: var(--yellow, #ffc107); }

#formFichaRemoto { flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column; }
.panel-rem-cuerpo { flex: 1 1 auto; min-height: 0; overflow-y: auto; padding: 18px; }
.panel-rem-pie {
    flex: 0 0 auto;
    display: flex;
    gap: 9px;
    padding: 12px 18px;
    border-top: 1px solid #e5e7eb;
    background: #fff;
}
.btn-rem-guardar,
.btn-rem-cancelar {
    height: 34px;
    border-radius: 6px;
    padding: 0 16px;
    font-family: inherit;
    font-size: 12.5px;
    font-weight: 800;
    cursor: pointer;
    white-space: nowrap;
}
.btn-rem-guardar { border: 1px solid #111; background: #111; color: var(--yellow, #ffc107); }
.btn-rem-guardar:hover { background: var(--yellow, #ffc107); border-color: var(--yellow, #ffc107); color: #111; }
.btn-rem-cancelar { border: 1px solid #cfd6de; background: #fff; color: #4b5563; }
.btn-rem-cancelar:hover { background: #f3f5f8; color: #111; }

.rem-grupo { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 14px 16px; margin-bottom: 13px; }
.rem-grupo-titulo {
    margin: 0 0 12px;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .5px;
    color: #111;
    border-left: 4px solid var(--yellow, #ffc107);
    padding-left: 9px;
}
.rem-datos { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px 18px; }
.rem-dato { min-width: 0; }
.rem-dato.ancho { grid-column: 1 / -1; }
.rem-dato .rotulo {
    display: block;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .4px;
    color: #6b7684;
    margin-bottom: 3px;
}
.rem-dato input,
.rem-dato select {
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
.rem-dato input:focus,
.rem-dato select:focus { border-color: var(--yellow, #ffc107); box-shadow: 0 0 0 3px rgba(255,193,7,.18); }
.rem-dato .mono-campo { font-family: Consolas, monospace; }
.rem-pista { display: block; margin-top: 5px; font-size: 11px; font-weight: 800; color: #7c8797; line-height: 1.3; }

/* El buscador de personas del panel: mismo cuadro amarillo del resto. */
.rem-master-box {
    border: 1px solid #ffe08a;
    border-left: 5px solid var(--yellow, #ffc107);
    background: #fffaf0;
    border-radius: 12px;
    padding: 12px;
}
.rem-master-title {
    display: flex;
    align-items: center;
    gap: 8px;
    color: #6c5700;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    margin-bottom: 8px;
}
.rem-search-wrap { position: relative; }
.rem-search-wrap > i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #8b7a3f; }
.rem-search-input {
    width: 100%;
    height: 40px;
    border: 2px solid var(--yellow, #ffc107);
    border-radius: 10px;
    background: #fff;
    padding: 0 12px 0 36px;
    font-size: 12px;
    font-weight: 900;
    color: #111;
    outline: none;
    font-family: inherit;
    box-sizing: border-box;
}
.rem-master-help { display: block; margin-top: 7px; font-size: 10.5px; font-weight: 800; color: #6c5700; line-height: 1.3; }
.rem-results {
    display: none;
    margin-top: 9px;
    border: 1px solid #eee;
    border-radius: 12px;
    background: #fff;
    max-height: 235px;
    overflow-y: auto;
    box-shadow: 0 12px 22px rgba(0,0,0,.08);
}
.rem-results.show { display: block; }
.rem-item {
    width: 100%;
    border: 0;
    border-bottom: 1px solid #f0f0f0;
    background: #fff;
    text-align: left;
    padding: 10px 12px;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 10px;
    align-items: center;
    font-family: inherit;
    cursor: pointer;
}
.rem-item:last-child { border-bottom: 0; }
.rem-item:hover { background: #fff8df; }
.rem-item-titulo { display: block; font-size: 12.5px; font-weight: 900; color: #111; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.rem-item-meta { display: block; margin-top: 3px; font-size: 10.8px; font-weight: 800; color: #666; line-height: 1.25; }
.rem-pill {
    height: 24px;
    border-radius: 999px;
    padding: 0 9px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 9.5px;
    font-weight: 900;
    text-transform: uppercase;
    white-space: nowrap;
    background: #e8f7ee;
    color: #147a35;
}
.rem-pill.gris { background: #fff3cd; color: #8a6500; }
.rem-empty { padding: 12px; background: #f8f9fa; color: #666; font-size: 12px; font-weight: 900; }

/* Quiénes usan esta misma credencial. */
.rem-quienes { display: flex; flex-direction: column; gap: 7px; }
.rem-quien-chip {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    border: 1px solid #e5e7eb;
    border-radius: 9px;
    padding: 8px 11px;
    background: #fbfcfd;
    font-size: 12.5px;
    font-weight: 900;
    color: #111;
}
.rem-quien-datos { min-width: 0; }
.rem-quien-chip span {
    display: block;
    margin-top: 2px;
    font-size: 10.8px;
    font-weight: 800;
    color: #6b7684;
}
.rem-quien-chip.actual { border-color: var(--yellow, #ffc107); background: #fffdf3; }

/* Sacarle el remoto a esa persona: la credencial no se borra, queda libre. */
.rem-quien-quitar {
    flex: 0 0 auto;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 28px;
    padding: 0 10px;
    border: 1px solid #f0c9c9;
    border-radius: 7px;
    background: #fff5f5;
    color: #b42318;
    font-family: inherit;
    font-size: 10.5px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .3px;
    cursor: pointer;
    transition: .15s ease;
}
.rem-quien-quitar:hover { background: #b42318; border-color: #b42318; color: #fff; }

/* El "+" que abre el buscador para sumar otra persona a la credencial. */
.btn-rem-agregar {
    height: 34px;
    border: 1px dashed #b9c2cd;
    border-radius: 8px;
    background: #fff;
    color: #37414d;
    font-family: inherit;
    font-size: 11.5px;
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
.btn-rem-agregar:hover { border-style: solid; border-color: #111; background: #111; color: var(--yellow, #ffc107); }
.rem-aviso-persona {
    display: none;
    margin-top: 8px;
    padding: 8px 11px;
    border-radius: 8px;
    background: #e8f7ee;
    color: #147a35;
    font-size: 11.5px;
    font-weight: 800;
    line-height: 1.35;
}
.rem-aviso-persona.visible { display: block; }
.rem-aviso-persona b { color: #0d5c26; }

@media (max-width: 1100px) {
    .panel-remoto { width: 100%; }
    .rem-datos { grid-template-columns: minmax(0, 1fr); }
}
    </style>
</head>
<body class="<?= esAdmin() ? 'modo-admin' : 'modo-soporte solo-lectura-remotos' ?>">

    <?php include 'sidebar.php'; ?>

    <div class="main-content">
        <?php /* La barra de arriba se sacó: el título ahora es uno solo y vive en el
                 listado, junto con el buscador de personas y el botón de crear. */ ?>
        <div class="page-content">

            <?php if (esAdmin()): ?>
            <div class="form-column">
                <div class="box">
                    <div class="box-title-row">
                        <div>
                            <h2 class="box-title"><i class="fas fa-user-plus" style="color:var(--topbar-bg);"></i> Crear / Editar Remoto</h2>
                            <small class="maestro-sub" id="remMaestroSub">Aprieta una fila del listado para cargarla acá.</small>
                        </div>
                        <button type="button" class="btn-new-crud" onclick="nuevoRemotoMaestro()" title="Dejar el formulario en blanco para cargar un remoto nuevo">
                            <i class="fas fa-plus"></i> Nuevo
                        </button>
                    </div>

                    <?php if ($mensaje): ?>
                        <div class="alert-ok"><i class="fas fa-check-circle"></i> <?= h($mensaje) ?></div>
                    <?php endif; ?>

                    <?php if ($error): ?>
                        <div class="alert-error"><i class="fas fa-triangle-exclamation"></i> <?= h($error) ?></div>
                    <?php endif; ?>

                    <form action="remotos.php" method="POST" id="formRemoto" autocomplete="off" onsubmit="return confirmarGuardarRemoto(event)">
                        <input type="hidden" name="id" id="rem_id">
                        <input type="hidden" name="escritorio_remoto_id" id="escritorio_remoto_id">
                        <input type="hidden" name="asignar_rut" id="asignar_rut">

                        <div class="section-header">1. Quién usará este remoto</div>

                        <div class="form-group">
                            <label>Buscar usuario del sistema</label>
                            <input type="text" id="usuarioBuscadorAsignar" class="form-control" placeholder="Buscar por nombre, correo o sucursal..." autocomplete="off" oninput="buscarUsuariosAsignar()" onfocus="buscarUsuariosAsignar()">
                            <div class="form-help">Al seleccionar un usuario se completan automáticamente Sucursal, Nombre y cargo en el maestro. La misma credencial puede quedar asociada a más de una persona.</div>
                            <div id="usuariosCredencialActual" class="assigned-users-box">
                                <div class="assigned-users-title">Usuarios agregados a esta credencial</div>
                                <div id="usuariosCredencialLista" class="assigned-users-list"></div>
                            </div>
                            <div id="usuarioAsignadoPreview" class="selected-user-card" style="display:none;"></div>
                            <div id="usuarioPickerResults" class="user-picker-results"></div>
                        </div>

                        <div class="section-header">2. Maestro remoto / datos del Excel</div>

                        <div class="form-grid-2">
                            <div class="form-group">
                                <label>Sucursal</label>
                                <input type="text" name="asignado_2" id="rem_asig2" class="form-control" autocomplete="off" placeholder="Ej: Antofagasta">
                            </div>
                            <div class="form-group">
                                <label>Nombre</label>
                                <input type="text" name="asignado_1" id="rem_asig1" class="form-control" autocomplete="off" placeholder="Ej: Leonardo Rojas">
                            </div>
                        </div>

                        <div class="form-grid-2">
                            <div class="form-group">
                                <label>cargo</label>
                                <input type="text" name="tipo_conexion" id="rem_tipo" class="form-control" autocomplete="off" placeholder="Ej: Jefe Sucursal">
                            </div>
                            <div class="form-group">
                                <label>Usuario Nuevo</label>
                                <input type="text" name="usuario" id="rem_usuario" class="form-control" required autocomplete="new-password" placeholder="Ej: Antofagasta01">
                            </div>
                        </div>

                        <div class="form-grid-2">
                            <div class="form-group">
                                <label>Claves</label>
                                <input type="text" name="clave_remoto" id="rem_clave_remoto" class="form-control" autocomplete="new-password" placeholder="Clave del remoto">
                            </div>
                            <div class="form-group">
                                <label>Servidor</label>
                                <select name="servidor" id="rem_servidor" class="form-control" required>
                                    <option value="">-- Seleccionar --</option>
                                    <option value="TS">TS</option>
                                    <option value="TS1">TS1</option>
                                    <option value="TS2">TS2</option>
                                    <option value="TS3">TS3</option>
                                    <option value="TS4">TS4</option>
                                    <option value="TS5">TS5</option>
                                    <option value="TS6">TS6</option>
                                    <option value="TS7">TS7</option>
                                </select>
                            </div>
                        </div>

                        <div class="form-group">
                            <label>ip del servidor</label>
                            <input type="text" name="asignado_3" id="rem_asig3" class="form-control" autocomplete="off" placeholder="Ej: 216.241.24.107:55008">
                        </div>

                        <div class="section-header">3. SAP (opcional)</div>

                        <div class="form-grid-2">
                            <div class="form-group">
                                <label>Usuario SAP</label>
                                <input type="text" name="usuario_sap" id="rem_usu_sap" class="form-control">
                            </div>
                            <div class="form-group">
                                <label>Clave SAP</label>
                                <input type="text" name="clave_sap" id="rem_clave_sap" class="form-control">
                            </div>
                        </div>

                        <?php /* Los tres en una línea y pegados al pie, igual que en los
                                 maestros de usuarios, equipos e impresoras. */ ?>
                        <div class="crud-actions-remoto">
                            <button type="submit" class="btn-save"><i class="fas fa-save"></i> Guardar</button>
                            <button type="reset" class="btn-save btn-secondary" onclick="limpiarFormularioRemoto()">Limpiar</button>
                            <button type="button" id="btnEliminarCrud" class="btn-save btn-danger-crud" onclick="confirmarEliminarDesdeCrud()" style="display:none;"><i class="fas fa-trash"></i> Eliminar</button>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <div class="table-column">
                <div class="box">
                    <div class="box-title">
                        <i class="fas fa-list"></i> Listado de Remotos
                        <span class="badge-free"><?= (int)$total_remotos_catalogo ?> remotos totales</span>

                        <div class="rem-titulo-acciones">
                            <?php /* El buscador de personas para ver su mapa relacional venía en
                                     la barra de arriba; se pasa acá para no perderlo. */ ?>
                            <div class="search-box">
                                <i class="fas fa-search"></i>
                                <input type="text" id="q" placeholder="Buscar usuario para ver su mapa relacional..." autocomplete="off">
                                <div id="results"></div>
                            </div>
                            <?php if (esAdmin()): ?>
                                <?php /* Carga por archivo: compara el Excel con lo que ya está y
                                         agrega solo los que faltan. */ ?>
                                <a class="btn-nuevo-remoto" href="remotos_carga.php" style="text-decoration:none;">
                                    <i class="fas fa-file-csv"></i> Cargar del Excel
                                </a>
                                <button type="button" class="btn-nuevo-remoto" onclick="nuevaFichaRemoto()">
                                    <i class="fas fa-plus"></i> Nuevo remoto
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="search-list-container">
                        <i class="fas fa-search"></i>
                        <input type="text" id="remSearch" class="search-list-input" placeholder="Buscar sucursal, nombre, cargo, usuario nuevo, servidor o IP..." onkeyup="filterTable()">
                    </div>

                    <?php /* Este div es el que scrollea: si el que scrollea fuera la
                             columna, la cabecera negra no se quedaría pegada arriba. */ ?>
                    <div class="rem-list-scroll">
                        <table id="remTable">
                            <thead>
                                <tr>
                                    <?php /* Un dato por celda y una línea por celda, igual que en
                                             usuarios, equipos e impresoras. */ ?>
                                    <th class="col-num">#</th>
                                    <th style="width:15%;">Sucursal</th>
                                    <th style="width:22%;">Nombre</th>
                                    <th style="width:16%;">Cargo</th>
                                    <th style="width:17%;">Usuario nuevo</th>
                                    <th class="col-clave">Clave</th>
                                    <th class="col-servidor">Servidor</th>
                                    <th style="width:20%;">IP del servidor</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $filaNumRem = 0; ?>
                                <?php foreach ($remotos as $r): ?>
                                <?php
                                    $filaNumRem++;
                                    $vacioRem   = '<span class="vacio">—</span>';
                                    $sucRem     = trim((string)($r['asignado_2'] ?? ''));
                                    $nombreRem  = trim((string)($r['asignado_1'] ?? ''));
                                    $cargoRem   = trim((string)($r['tipo_conexion'] ?? ''));
                                    $usuarioRem = trim((string)($r['usuario'] ?? ''));
                                    $claveRem   = trim((string)($r['clave_remoto'] ?? ''));
                                    $servRem    = trim((string)($r['servidor'] ?? ''));
                                    $ipRem      = trim((string)($r['asignado_3'] ?? ''));
                                    $sapRem     = trim((string)($r['usuario_sap'] ?? ''));
                                ?>
                                <tr class="rem-row" data-rem-id="<?= (int)($r['id'] ?? 0) ?>" <?php if (esAdmin()): ?>onclick='abrirFichaRemoto(<?= h(json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>, this)' title="Aprieta la fila para cargar este remoto en el maestro"<?php else: ?>title="Registro de remoto"<?php endif; ?>>
                                    <td class="col-num"><?= (int)$filaNumRem ?></td>

                                    <td title="<?= h($sucRem) ?>"><?= $sucRem !== '' ? '<b>' . h($sucRem) . '</b>' : $vacioRem ?></td>

                                    <td title="<?= h($nombreRem) ?>"><?= $nombreRem !== '' ? h($nombreRem) : $vacioRem ?></td>

                                    <td title="<?= h($cargoRem) ?>"><?= $cargoRem !== '' ? h($cargoRem) : $vacioRem ?></td>

                                    <td class="td-usuario" title="<?= h($usuarioRem) ?><?= $sapRem !== '' ? ' · SAP: ' . h($sapRem) : '' ?>">
                                        <?= $usuarioRem !== '' ? h($usuarioRem) : $vacioRem ?>
                                        <?php if ($sapRem !== ''): ?>
                                            <i class="fas fa-database icono-extra" title="Usuario SAP: <?= h($sapRem) ?>"></i>
                                        <?php endif; ?>
                                    </td>

                                    <td class="col-clave" title="<?= h($claveRem) ?>">
                                        <?= $claveRem !== '' ? '<span class="mono">' . h($claveRem) . '</span>' : $vacioRem ?>
                                    </td>

                                    <td class="col-servidor" title="<?= h($servRem) ?>"><?= $servRem !== '' ? h($servRem) : $vacioRem ?></td>

                                    <td title="<?= h($ipRem) ?>"><?= $ipRem !== '' ? '<span class="mono">' . h($ipRem) . '</span>' : $vacioRem ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        </div>
    </div>

<?php if (esAdmin()): ?>
<?php /*
   LA FICHA DEL REMOTO
   Se aprieta una fila y entra este panel por la derecha, igual que en usuarios,
   equipos e impresoras. Los datos ya vienen con la fila, así que no se pide nada
   al servidor. Guarda por el mismo POST de siempre.
*/ ?>
<aside id="panelRemoto" class="panel-remoto" aria-hidden="true">
    <div class="panel-rem-head">
        <div class="panel-rem-quien">
            <span class="panel-rem-icono"><i class="fas fa-laptop-code"></i></span>
            <div>
                <h2 id="remFichaNombre">Ficha del remoto</h2>
                <span class="sub" id="remFichaSub"></span>
                <button type="button" class="rem-accion-cabecera" id="remFichaBorrar" onclick="eliminarDesdeLaFichaRemoto()">
                    <i class="fas fa-trash"></i> Eliminar remoto
                </button>
            </div>
        </div>
        <button type="button" class="panel-rem-cerrar" onclick="cerrarFichaRemoto()" title="Cerrar la ficha (Esc)">&times;</button>
    </div>

    <form action="remotos.php" method="POST" id="formFichaRemoto" autocomplete="off" onsubmit="return confirmarGuardarFichaRemoto(event)">
        <input type="hidden" name="id" id="remf_id">
        <input type="hidden" name="asignar_rut" id="remf_asignar_rut">

        <div class="panel-rem-cuerpo" id="remPanelCuerpo"></div>

        <div class="panel-rem-pie">
            <button type="submit" class="btn-rem-guardar">Guardar cambios</button>
            <button type="button" class="btn-rem-cancelar" onclick="cerrarFichaRemoto()">Cancelar cambios</button>
        </div>
    </form>
</aside>
<?php endif; ?>

<?php if (esAdmin()): ?>
<!-- MODAL GUARDAR REMOTO -->
<div id="modalGuardarRemoto" class="modal-center">
    <div class="modal-box">
        <h2>¿Guardar cambios?</h2>
        <p>Revisa bien los datos antes de guardar la credencial remota.</p>
        <div class="modal-info" id="guardarRemotoInfo">Credencial seleccionada</div>
        <div class="modal-actions">
            <button type="button" class="modal-cancel" onclick="cerrarGuardarRemoto()">Cancelar</button>
            <button type="button" class="modal-confirm" onclick="guardarRemotoConfirmado()">
                <i class="fas fa-check"></i> Sí, guardar
            </button>
        </div>
    </div>
</div>

<!-- MODAL ELIMINAR REMOTO -->
<div id="modalEliminarRemoto" class="modal-center">
    <div class="modal-box danger">
        <h2>¿Eliminar remoto?</h2>
        <p>Esta acción eliminará la credencial desde el listado de remotos.</p>
        <div class="modal-info" id="eliminarRemotoInfo">Credencial seleccionada</div>
        <div class="modal-actions">
            <button type="button" class="modal-cancel" onclick="cerrarEliminarRemoto()">Cancelar</button>
            <a href="#" id="linkEliminarRemoto" class="modal-delete">
                <i class="fas fa-trash"></i> Sí, eliminar
            </a>
        </div>
    </div>
</div>

<?php endif; ?>

<script>
    let submitRemotoPermitido = false;
    const remotosLibres = <?= json_encode($remotos_libres, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const remotosRegistrados = <?= json_encode($remotos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    let credencialSeleccionada = null;
    const usuariosActivos = <?= json_encode($usuarios_activos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

    // 1. AUTOCOMPLETADO GLOBAL (TOPBAR) APUNTA A MAPA.PHP
    const q = document.getElementById('q');
    const res = document.getElementById('results');

    q.addEventListener('input', function() {
        const val = this.value;
        if (val.length < 2) { res.style.display = 'none'; return; }

        fetch('api_buscar.php?q=' + encodeURIComponent(val))
            .then(r => r.json())
            .then(data => {
                res.innerHTML = '';
                if (data.length > 0) {
                    data.forEach(user => {
                        const div = document.createElement('div');
                        div.className = 'item';
                        div.innerHTML = `<div>${escapeHtml(user.nombre || '')}</div><small style="color:#888">${escapeHtml(user.sucursal || '')} - ${escapeHtml(user.cargo || '')}</small>`;
                        div.onclick = () => window.location.href = 'mapa.php?rut=' + encodeURIComponent(user.rut || '');
                        res.appendChild(div);
                    });
                    res.style.display = 'block';
                } else {
                    res.style.display = 'none';
                }
            })
            .catch(() => { res.style.display = 'none'; });
    });

    document.addEventListener('click', (e) => {
        if (e.target !== q) res.style.display = 'none';
        const userBox = document.getElementById('usuarioPickerResults');
        const userInput = document.getElementById('usuarioBuscadorAsignar');
        if (userBox && userInput && e.target !== userInput && !userBox.contains(e.target)) userBox.style.display = 'none';
    });

    function escapeHtml(value) {
        return String(value || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }


    function claveCredencial(d) {
        if (!d) return '';
        const usuario = normalizarTextoJs(d.usuario || d.usuario_remoto || '');
        const servidor = normalizarTextoJs(d.servidor || '');
        const ip = normalizarTextoJs(d.asignado_3 || d.ip_servidor || '');
        const clave = normalizarTextoJs(d.clave_remoto || '');
        return `${usuario}|${servidor}|${ip}|${clave}`;
    }

    function usuariosDeCredencial(d) {
        const key = claveCredencial(d);
        if (!key) return [];

        const vistos = new Set();
        return remotosRegistrados
            .filter(r => claveCredencial(r) === key)
            .filter(r => String(r.asignado_1 || '').trim() !== '')
            .filter(r => {
                const k = normalizarTextoJs(`${r.id || ''}|${r.asignado_1 || ''}|${r.asignado_2 || ''}`);
                if (vistos.has(k)) return false;
                vistos.add(k);
                return true;
            });
    }

    function renderUsuariosCredencial(d) {
        const box = document.getElementById('usuariosCredencialActual');
        const list = document.getElementById('usuariosCredencialLista');
        if (!box || !list) return;

        const usuarios = usuariosDeCredencial(d);

        if (!d || !claveCredencial(d)) {
            box.style.display = 'none';
            list.innerHTML = '';
            return;
        }

        box.style.display = 'block';

        if (!usuarios.length) {
            list.innerHTML = `
                <div class="assigned-user-chip">
                    <div>
                        Sin usuarios agregados todavía
                        <span class="meta">Busca un usuario activo abajo y guarda para agregarlo.</span>
                    </div>
                </div>
            `;
            return;
        }

        list.innerHTML = usuarios.map(u => `
            <div class="assigned-user-chip">
                <div>
                    ${escapeHtml(u.asignado_1 || 'Sin nombre')}
                    <span class="meta">${escapeHtml(u.asignado_2 || 'Sin sucursal')} · ${escapeHtml(u.usuario || '')} / ${escapeHtml(u.servidor || '')}</span>
                </div>
                <button type="button" class="remove-user" title="Quitar usuario de esta credencial"
                        data-id="${escapeHtml(String(u.id || ''))}"
                        data-nombre="${escapeHtml(u.asignado_1 || 'esta persona')}"
                        data-total="${usuarios.length}"
                        onclick="quitarPersonaDeLaFichaRemoto(this)">×</button>
            </div>
        `).join('');
    }

    function confirmarQuitarUsuarioCredencial(id, nombre, total) {
        if (!id) return;

        /* Si esa persona es la única que la usa, la credencial igual se conserva:
           queda sin asignado y disponible. Conviene decirlo, porque si no parece
           que se va a borrar el remoto. */
        const quedanOtros = Number(total || 0) > 1;

        const info = document.getElementById('eliminarRemotoInfo');
        if (info) {
            info.innerHTML = `Se le quita el remoto a <b>${escapeHtml(nombre || 'esta persona')}</b>.<br>` +
                (quedanOtros
                    ? 'La credencial queda igual para las demás personas que la usan.'
                    : 'La credencial no se borra: queda disponible para entregarla a otra persona.');
        }

        const link = document.getElementById('linkEliminarRemoto');
        if (link) {
            link.href = 'remotos.php?unassign=' + encodeURIComponent(id);
            link.innerHTML = '<i class="fas fa-user-minus"></i> Sí, quitar';
        }

        const titulo = document.querySelector('#modalEliminarRemoto .modal-box h2');
        const texto = document.querySelector('#modalEliminarRemoto .modal-box p');
        if (titulo) titulo.textContent = '¿Quitar el remoto a esta persona?';
        if (texto) {
            texto.textContent = 'Se le saca el remoto a esa persona y se le limpia en su ficha de usuario. '
                + 'El usuario remoto, la clave, el servidor y la IP no se tocan.';
        }

        const modal = document.getElementById('modalEliminarRemoto');
        if (modal) modal.style.display = 'flex';
    }

    function getRemotoLibreById(id) {
        return remotosLibres.find(r => String(r.id) === String(id)) || null;
    }

    function getUsuarioByRut(rut) {
        return usuariosActivos.find(u => String(u.rut) === String(rut)) || null;
    }

    function setSelectValue(selectId, value) {
        const sel = document.getElementById(selectId);
        if (!sel) return;
        const exists = Array.from(sel.options).some(opt => opt.value === value);
        if (!exists && value) {
            const opt = document.createElement('option');
            opt.value = value;
            opt.textContent = value;
            sel.appendChild(opt);
        }
        sel.value = value || '';
    }

    function aplicarRemotoLibre() {
        const sel = document.getElementById('selector_remoto_libre');
        if (!sel) return;
        const id = sel.value || '';
        const r = getRemotoLibreById(id);
        const preview = document.getElementById('preview_remoto_libre');

        document.getElementById('escritorio_remoto_id').value = id;

        if (!r) {
            credencialSeleccionada = null;
            renderUsuariosCredencial(null);
            if (preview) {
                preview.style.display = 'none';
                preview.innerHTML = '';
            }
            return;
        }

        document.getElementById('rem_asig2').value = r.sucursal || '';
        document.getElementById('rem_asig1').value = r.nombre_usuario || '';
        document.getElementById('rem_tipo').value = r.cargo || '';
        document.getElementById('rem_usuario').value = r.usuario_remoto || '';
        document.getElementById('rem_clave_remoto').value = r.clave_remoto || '';
        setSelectValue('rem_servidor', r.servidor || '');
        document.getElementById('rem_asig3').value = r.ip_servidor || '';
        credencialSeleccionada = {
            id: '',
            usuario: r.usuario_remoto || '',
            servidor: r.servidor || '',
            clave_remoto: r.clave_remoto || '',
            asignado_2: r.sucursal || '',
            asignado_3: r.ip_servidor || ''
        };
        renderUsuariosCredencial(credencialSeleccionada);

        if (preview) {
            preview.style.display = 'block';
            preview.innerHTML = `
                <b>Credencial seleccionada:</b> ${escapeHtml(r.usuario_remoto || '')} · ${escapeHtml(r.servidor || '')}<br>
                IP: ${escapeHtml(r.ip_servidor || 'Sin IP')} · Sucursal: ${escapeHtml(r.sucursal || 'Sin sucursal')}
            `;
        }

        const inputUsuario = document.getElementById('usuarioBuscadorAsignar');
        if (inputUsuario && !inputUsuario.value) buscarUsuariosAsignar();
    }

    function normalizarTextoJs(v) {
        return String(v || '')
            .toLowerCase()
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/[^a-z0-9@. ]+/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();
    }

    function sucursalCredencialActual() {
        if (credencialSeleccionada && credencialSeleccionada.asignado_2) {
            return String(credencialSeleccionada.asignado_2 || '').trim();
        }
        const sucursalForm = document.getElementById('rem_asig2');
        return sucursalForm ? String(sucursalForm.value || '').trim() : '';
    }

    function buscarUsuariosAsignar() {
        const input = document.getElementById('usuarioBuscadorAsignar');
        const box = document.getElementById('usuarioPickerResults');
        if (!input || !box) return;

        const q = normalizarTextoJs(input.value);
        const sucursalCred = normalizarTextoJs(sucursalCredencialActual());
        let lista = usuariosActivos.slice();

        if (q) {
            lista = lista.filter(u => {
                const texto = normalizarTextoJs(`${u.nombre || ''} ${u.correo || ''} ${u.sucursal || ''} ${u.cargo || ''}`);
                return texto.includes(q);
            });
        } else if (sucursalCred) {
            const porSucursal = lista.filter(u => normalizarTextoJs(u.sucursal || '') === sucursalCred);
            if (porSucursal.length > 0) lista = porSucursal;
        }

        lista = lista.slice(0, 40);

        if (!lista.length) {
            box.innerHTML = '<div class="user-picker-item"><span>Sin resultados. Puedes escribir asignado manualmente si corresponde.</span></div>';
            box.style.display = 'block';
            return;
        }

        box.innerHTML = lista.map(u => `
            <div class="user-picker-item" onclick="seleccionarUsuarioAsignar('${escapeHtml(String(u.rut || ''))}')">
                <b>${escapeHtml(u.nombre || 'Sin nombre')}</b>
                <span>${escapeHtml(u.correo || 'Sin correo')} · ${escapeHtml(u.sucursal || 'Sin sucursal')} · ${escapeHtml(u.cargo || 'Sin cargo')}</span>
            </div>
        `).join('');
        box.style.display = 'block';
    }

    function seleccionarUsuarioAsignar(rut) {
        const u = getUsuarioByRut(rut);
        const hidden = document.getElementById('asignar_rut');
        const input = document.getElementById('usuarioBuscadorAsignar');
        const box = document.getElementById('usuarioPickerResults');
        const preview = document.getElementById('usuarioAsignadoPreview');
        if (!u || !hidden) return;

        hidden.value = u.rut || '';
        if (input) input.value = u.nombre || '';
        if (box) box.style.display = 'none';

        document.getElementById('rem_asig1').value = u.nombre || '';
        document.getElementById('rem_asig2').value = u.sucursal || '';
        const tipo = document.getElementById('rem_tipo');
        if (tipo) tipo.value = u.cargo || '';

        if (preview) {
            preview.style.display = 'block';
            preview.innerHTML = `
                <div class="assigned-user-chip pending">
                    <div>
                        ${escapeHtml(u.nombre || '')}
                        <span class="meta">Usuario por agregar · ${escapeHtml(u.correo || 'Sin correo')} · ${escapeHtml(u.sucursal || 'Sin sucursal')}</span>
                    </div>
                    <button type="button" class="remove-user" title="Quitar selección" onclick="limpiarUsuarioAsignado()">×</button>
                </div>
            `;
        }
    }

    function limpiarUsuarioAsignado() {
        const hidden = document.getElementById('asignar_rut');
        const input = document.getElementById('usuarioBuscadorAsignar');
        const preview = document.getElementById('usuarioAsignadoPreview');
        const box = document.getElementById('usuarioPickerResults');
        if (hidden) hidden.value = '';
        if (input) input.value = '';
        if (preview) { preview.style.display = 'none'; preview.innerHTML = ''; }
        if (box) { box.style.display = 'none'; box.innerHTML = ''; }
    }

    function aplicarUsuarioAsignado() {
        const rut = document.getElementById('asignar_rut').value || '';
        if (rut) seleccionarUsuarioAsignar(rut);
    }

    function limpiarFormularioRemoto() {
        const form = document.getElementById('formRemoto');
        if (form) form.reset();

        document.getElementById('rem_id').value = '';
        document.getElementById('escritorio_remoto_id').value = '';
        const selectorRemotoLibre = document.getElementById('selector_remoto_libre');
        if (selectorRemotoLibre) selectorRemotoLibre.value = '';
        document.getElementById('rem_asig2').value = '';
        document.getElementById('rem_asig1').value = '';
        document.getElementById('rem_tipo').value = '';
        document.getElementById('rem_usuario').value = '';
        document.getElementById('rem_servidor').value = '';
        document.getElementById('rem_asig3').value = '';
        document.getElementById('rem_clave_remoto').value = '';
        document.getElementById('rem_usu_sap').value = '';
        document.getElementById('rem_clave_sap').value = '';

        limpiarUsuarioAsignado();

        const preview = document.getElementById('preview_remoto_libre');
        if (preview) {
            preview.style.display = 'none';
            preview.innerHTML = '';
        }
        const btnEliminar = document.getElementById('btnEliminarCrud');
        if (btnEliminar) btnEliminar.style.display = 'none';
        credencialSeleccionada = null;
        renderUsuariosCredencial(null);
        if (typeof marcarFilaSeleccionada === 'function') marcarFilaSeleccionada(null);
        if (typeof textoMaestroRemoto === 'function') textoMaestroRemoto(null);
    }

    // 2. BUSCADOR LOCAL DE LA TABLA
    function filterTable() {
        let input = document.getElementById("remSearch");
        let filter = input.value.toLowerCase();
        let table = document.getElementById("remTable");
        let tr = table.getElementsByTagName("tr");

        for (let i = 1; i < tr.length; i++) {
            let visible = false;
            let tds = tr[i].getElementsByTagName("td");
            for (let j = 0; j < tds.length; j++) {
                if (tds[j] && tds[j].innerText.toLowerCase().indexOf(filter) > -1) {
                    visible = true;
                    break;
                }
            }
            tr[i].style.display = visible ? "" : "none";
        }
    }

    const busquedaInicialRemoto = <?= json_encode(trim((string)($_GET['buscar'] ?? '')), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    if (busquedaInicialRemoto) {
        const inputRemoto = document.getElementById('remSearch');
        if (inputRemoto) {
            inputRemoto.value = busquedaInicialRemoto;
            filterTable();
            inputRemoto.focus();
        }
    }

    // 3. LLENAR FORMULARIO PARA EDICIÓN
    function marcarFilaSeleccionada(row) {
        document.querySelectorAll('#remTable tbody tr').forEach(tr => {
            tr.classList.remove('row-selected');
            tr.classList.remove('fila-en-maestro');
        });
        if (row) {
            row.classList.add('row-selected');
            row.classList.add('fila-en-maestro');
        }
    }

    /* Deja dicho arriba del maestro qué remoto se está editando. */
    function textoMaestroRemoto(d) {
        const sub = document.getElementById('remMaestroSub');
        if (!sub) return;
        if (!d) {
            sub.textContent = 'Aprieta una fila del listado para cargarla acá.';
            return;
        }
        const partes = [];
        if (d.asignado_2) partes.push(d.asignado_2);
        if (d.asignado_1) partes.push(d.asignado_1);
        if (d.usuario) partes.push(d.usuario);
        sub.textContent = 'Editando: ' + (partes.length ? partes.join(' · ') : 'remoto sin datos');
    }

    /* Botón "Nuevo": deja el maestro en blanco y pone el foco en la sucursal. */
    function nuevoRemotoMaestro() {
        limpiarFormularioRemoto();
        const sub = document.getElementById('remMaestroSub');
        if (sub) sub.textContent = 'Remoto nuevo: llena los datos y guarda.';
        const suc = document.getElementById('rem_asig2');
        if (suc) suc.focus();
    }

    /* =========================================================
       LA FICHA DEL REMOTO
       El panel ancho que se abre encima del listado, igual que en las otras
       secciones. Los datos vienen con la fila, así que abrir es instantáneo. El
       maestro escondido se sigue cargando porque de ahí sale el borrado.
       ========================================================= */
    let remotoEnFicha = null;

    function valorRem(v) {
        const t = String(v ?? '').trim();
        if (t === '' || ['NULL', 'N/A', '-', '—'].includes(t.toUpperCase())) return '';
        return t;
    }

    function grupoRem(titulo, html) {
        return '<div class="rem-grupo"><h3 class="rem-grupo-titulo">' + escapeHtml(titulo) + '</h3>' +
               '<div class="rem-datos">' + html + '</div></div>';
    }

    function campoRem(rotulo, nombre, valor, opciones) {
        const o = opciones || {};
        const id = 'remf_' + nombre;
        return '<div class="rem-dato' + (o.ancho ? ' ancho' : '') + '">' +
               '<label class="rotulo" for="' + id + '">' + escapeHtml(rotulo) + '</label>' +
               '<input type="text" name="' + nombre + '" id="' + id + '"' +
               ' class="' + (o.mono ? 'mono-campo' : '') + '"' +
               ' value="' + escapeHtml(String(valor ?? '').trim()) + '"' +
               ' placeholder="' + escapeHtml(o.pista || '') + '"' +
               (o.requerido ? ' required' : '') + '>' +
               (o.ayuda ? '<small class="rem-pista">' + escapeHtml(o.ayuda) + '</small>' : '') +
               '</div>';
    }

    /* Un campo que no se muestra pero igual viaja al guardar: el guardado escribe
       siempre las mismas columnas, así que lo que no viaja se borra. */
    function ocultoRem(nombre, valor) {
        return '<input type="hidden" name="' + nombre + '" id="remf_' + nombre + '" value="' +
               escapeHtml(String(valor ?? '').trim()) + '">';
    }

    /* El servidor sale de la misma lista fija del maestro. */
    function selectServidorRem(valor) {
        const v = valorRem(valor);
        const lista = ['TS', 'TS1', 'TS2', 'TS3', 'TS4', 'TS5', 'TS6', 'TS7'];
        if (v !== '' && !lista.includes(v)) lista.push(v);
        return '<div class="rem-dato"><label class="rotulo" for="remf_servidor">Servidor</label>' +
               '<select name="servidor" id="remf_servidor" required>' +
               '<option value="">-- Seleccionar --</option>' +
               lista.map(x => '<option value="' + escapeHtml(x) + '"' + (x === v ? ' selected' : '') + '>' +
                              escapeHtml(x) + '</option>').join('') +
               '</select></div>';
    }

    /*
       Quiénes usan esta misma credencial: la misma cuenta que hace el maestro.
       Cada persona trae su botón "Quitar" para sacarle el remoto. Ojo: quitar NO
       borra la credencial, la deja sin asignado y disponible para otra persona.
       Para borrar la credencial completa está "Eliminar remoto", arriba.
    */
    function quienesUsanRem(d) {
        const usuarios = usuariosDeCredencial(d) || [];
        if (!usuarios.length) {
            return '<div class="rem-dato ancho"><div class="rem-quien-chip">' +
                   '<div class="rem-quien-datos">Sin nadie más' +
                   '<span>Esta credencial no está entregada a nadie: queda disponible.</span>' +
                   '</div></div></div>';
        }
        const actual = String(d.id || '');
        return '<div class="rem-dato ancho"><div class="rem-quienes">' +
               usuarios.map(u => {
                   const esActual = String(u.id || '') === actual;
                   const nombre = valorRem(u.asignado_1) || 'Sin nombre';
                   const meta = [valorRem(u.asignado_2) || 'Sin sucursal', valorRem(u.usuario), valorRem(u.servidor)]
                       .filter(Boolean).join(' · ');
                   /* El nombre viaja en data-* y no dentro del onclick: así un
                      apellido con apóstrofe no rompe la llamada. */
                   return '<div class="rem-quien-chip' + (esActual ? ' actual' : '') + '">' +
                          '<div class="rem-quien-datos">' + escapeHtml(nombre) +
                          '<span>' + escapeHtml(meta) + (esActual ? ' · es este registro' : '') + '</span>' +
                          '</div>' +
                          '<button type="button" class="rem-quien-quitar"' +
                          ' data-id="' + escapeHtml(String(u.id || '')) + '"' +
                          ' data-nombre="' + escapeHtml(nombre) + '"' +
                          ' data-total="' + usuarios.length + '"' +
                          ' title="Sacarle este remoto a ' + escapeHtml(nombre) + '"' +
                          ' onclick="quitarPersonaDeLaFichaRemoto(this)">' +
                          '<i class="fas fa-user-minus"></i> Quitar</button>' +
                          '</div>';
               }).join('') +
               '</div></div>';
    }

    /* Botón "Quitar" de la ficha: lee los datos del propio botón y abre el aviso. */
    function quitarPersonaDeLaFichaRemoto(btn) {
        if (!btn) return;
        confirmarQuitarUsuarioCredencial(
            btn.dataset.id || '',
            btn.dataset.nombre || 'esta persona',
            Number(btn.dataset.total || 1)
        );
    }

    /*
       EL BUSCADOR PARA SUMAR OTRA PERSONA A ESTA CREDENCIAL
       Se abre con el botón "+ Agregar otro usuario". Al elegir a alguien y guardar,
       el mismo remoto queda también para esa persona: el servidor crea un registro
       nuevo con esta credencial y no se lo quita a quien ya lo tenía.
    */
    function buscadorPersonasRem(d) {
        const yaTiene = (usuariosDeCredencial(d) || []).map(u => String(valorRem(u.asignado_1)).toLowerCase());
        let filas = '';

        (usuariosActivos || []).forEach(u => {
            const nombre = valorRem(u.nombre);
            if (nombre === '') return;
            const loTiene = yaTiene.includes(nombre.toLowerCase());
            const meta = [valorRem(u.sucursal), valorRem(u.cargo), valorRem(u.correo)].filter(Boolean).join(' · ');
            filas += '<button type="button" class="rem-item"' +
                     ' data-buscar="' + escapeHtml((nombre + ' ' + meta).toLowerCase()) + '"' +
                     ' data-rut="' + escapeHtml(String(u.rut || '')) + '"' +
                     ' data-nombre="' + escapeHtml(nombre) + '"' +
                     ' data-sucursal="' + escapeHtml(valorRem(u.sucursal)) + '"' +
                     ' data-cargo="' + escapeHtml(valorRem(u.cargo)) + '"' +
                     ' onclick="elegirPersonaRem(this)">' +
                     '<span><span class="rem-item-titulo">' + escapeHtml(nombre) + '</span>' +
                     '<span class="rem-item-meta">' + escapeHtml(meta || 'Sin sucursal') + '</span></span>' +
                     '<span class="rem-pill' + (loTiene ? '' : ' gris') + '">' + (loTiene ? 'Ya lo tiene' : 'Agregar') + '</span></button>';
        });

        return '<div class="rem-master-box">' +
               '<div class="rem-master-title"><i class="fas fa-user-plus"></i> Buscar a quién más le sirve este remoto</div>' +
               '<div class="rem-search-wrap"><i class="fas fa-search"></i>' +
               '<input type="text" id="remf_buscarPersona" class="rem-search-input" autocomplete="off" ' +
               'placeholder="Buscar por nombre, correo, sucursal o cargo..." onfocus="abrirListaPersonasRem()" ' +
               'onclick="abrirListaPersonasRem()" oninput="filtrarPersonasRem()">' +
               '</div>' +
               '<div id="remf_listaPersonas" class="rem-results">' +
               (filas || '<div class="rem-empty">No hay usuarios activos para elegir.</div>') +
               '</div>' +
               '<span class="rem-master-help">Al apretar una persona y guardar, este mismo remoto queda también para ella. A quien ya lo tenía no se le quita.</span>' +
               '<div id="remf_avisoPersona" class="rem-aviso-persona"></div>' +
               '</div>';
    }

    /* El "+" del apartado: muestra u oculta el buscador. */
    function mostrarBuscadorPersonasRem() {
        const caja = document.getElementById('remf_cajaPersonas');
        const boton = document.getElementById('remf_botonAgregar');
        if (!caja) return;

        const abierto = caja.style.display === 'none' || caja.style.display === '';
        caja.style.display = abierto ? 'block' : 'none';
        if (boton) {
            boton.innerHTML = abierto
                ? '<i class="fas fa-xmark"></i> Cerrar el buscador'
                : '<i class="fas fa-plus"></i> Agregar otro usuario';
        }
        if (abierto) {
            abrirListaPersonasRem();
            const campo = document.getElementById('remf_buscarPersona');
            if (campo) campo.focus();
        }
    }

    function abrirListaPersonasRem() {
        const lista = document.getElementById('remf_listaPersonas');
        if (!lista) return;
        lista.querySelectorAll('.rem-item').forEach(i => { i.style.display = 'grid'; });
        const vacio = lista.querySelector('.rem-empty.sin-coincidencias');
        if (vacio) vacio.remove();
        lista.classList.add('show');
    }

    function filtrarPersonasRem() {
        const lista = document.getElementById('remf_listaPersonas');
        const campo = document.getElementById('remf_buscarPersona');
        if (!lista || !campo) return;

        const q = String(campo.value || '').trim().toLowerCase();
        if (q === '') { abrirListaPersonasRem(); return; }

        let visibles = 0;
        lista.querySelectorAll('.rem-item').forEach(i => {
            const calza = (i.dataset.buscar || '').includes(q);
            i.style.display = calza ? 'grid' : 'none';
            if (calza) visibles++;
        });

        lista.classList.add('show');
        let vacio = lista.querySelector('.rem-empty.sin-coincidencias');
        if (visibles === 0 && !vacio) {
            vacio = document.createElement('div');
            vacio.className = 'rem-empty sin-coincidencias';
            vacio.textContent = 'No hay personas que calcen con esa búsqueda.';
            lista.appendChild(vacio);
        } else if (visibles > 0 && vacio) {
            vacio.remove();
        }
    }

    function elegirPersonaRem(btn) {
        if (!btn) return;
        document.getElementById('remf_asignar_rut').value = btn.dataset.rut || '';
        document.getElementById('remf_asignado_1').value = btn.dataset.nombre || '';
        document.getElementById('remf_asignado_2').value = btn.dataset.sucursal || '';
        /* El cargo pasa a ser el de esa persona: el registro nuevo es suyo. */
        const cargo = document.getElementById('remf_tipo_conexion');
        if (cargo && String(btn.dataset.cargo || '').trim() !== '') cargo.value = btn.dataset.cargo;

        /* Como los campos van escondidos, la persona elegida se muestra arriba. */
        actualizarCabeceraFichaRemoto();

        /* Y se avisa dentro del buscador qué va a pasar al guardar. */
        const aviso = document.getElementById('remf_avisoPersona');
        if (aviso) {
            aviso.innerHTML = '<i class="fas fa-circle-check"></i> Al guardar, este remoto queda también para <b>' +
                              escapeHtml(btn.dataset.nombre || 'esa persona') + '</b>.';
            aviso.classList.add('visible');
        }

        const buscador = document.getElementById('remf_buscarPersona');
        if (buscador) buscador.value = '';
        const lista = document.getElementById('remf_listaPersonas');
        if (lista) lista.classList.remove('show');
    }

    function pintarFichaRemoto(d) {
        const datos = d || {};
        document.getElementById('remf_id').value = datos.id || '';
        document.getElementById('remf_asignar_rut').value = '';

        /* A quién está entregado el remoto no se toca desde acá: eso se hace en la
           ficha del usuario. Sucursal, nombre y cargo viajan escondidos porque el
           guardado escribe siempre esas columnas y si no vinieran se borrarían.
           Quién lo tiene se ve arriba, en la cabecera de la ficha. */
        let html = ocultoRem('asignado_2', datos.asignado_2) +
                   ocultoRem('asignado_1', datos.asignado_1) +
                   ocultoRem('tipo_conexion', datos.tipo_conexion);

        html += grupoRem('Datos del remoto',
            campoRem('Usuario nuevo', 'usuario', datos.usuario, {mono: true, requerido: true, pista: 'Ej: Antofagasta01'}) +
            campoRem('Claves', 'clave_remoto', datos.clave_remoto, {mono: true, pista: 'Clave del remoto'}) +
            selectServidorRem(datos.servidor) +
            campoRem('IP del servidor', 'asignado_3', datos.asignado_3, {mono: true, pista: 'Ej: 216.241.24.107:55008'})
        );

        html += grupoRem('SAP (opcional)',
            campoRem('Usuario SAP', 'usuario_sap', datos.usuario_sap, {mono: true}) +
            campoRem('Clave SAP', 'clave_sap', datos.clave_sap, {mono: true})
        );

        html += grupoRem('Quiénes usan esta misma credencial',
            quienesUsanRem(datos) +
            '<div class="rem-dato ancho">' +
            '<button type="button" class="btn-rem-agregar" id="remf_botonAgregar" onclick="mostrarBuscadorPersonasRem()">' +
            '<i class="fas fa-plus"></i> Agregar otro usuario</button>' +
            '</div>' +
            '<div class="rem-dato ancho" id="remf_cajaPersonas" style="display:none;">' +
            buscadorPersonasRem(datos) +
            '</div>'
        );

        document.getElementById('remPanelCuerpo').innerHTML = html;
    }

    /* La cabecera dice a quién está entregado el remoto y en qué servidor. Se
       vuelve a escribir cuando se elige otra persona, porque esos campos van
       escondidos en el formulario. */
    function actualizarCabeceraFichaRemoto() {
        const leer = (id) => { const el = document.getElementById(id); return el ? valorRem(el.value) : ''; };
        const usuario = leer('remf_usuario');
        const nombre = leer('remf_asignado_1');

        const titulo = document.getElementById('remFichaNombre');
        const sub = document.getElementById('remFichaSub');
        if (titulo) titulo.textContent = usuario || nombre || 'Remoto sin usuario';
        if (sub) {
            sub.textContent = [nombre || 'Sin persona asignada', leer('remf_asignado_2'),
                               leer('remf_tipo_conexion'), leer('remf_servidor'), leer('remf_asignado_3')]
                .filter(Boolean).join(' · ');
        }
    }

    function abrirFichaRemoto(d, row) {
        const panel = document.getElementById('panelRemoto');
        if (!panel) { editar(d, row); return; }

        /* El maestro escondido se sigue cargando: de ahí sale el borrado. */
        editar(d, row);
        remotoEnFicha = d || {};

        const borrar = document.getElementById('remFichaBorrar');
        if (borrar) borrar.disabled = false;

        pintarFichaRemoto(d);
        actualizarCabeceraFichaRemoto();
        panel.classList.add('abierto');
        panel.setAttribute('aria-hidden', 'false');
    }

    /* Un remoto nuevo: la misma ficha en blanco. Sin id, el servidor lo crea. */
    function nuevaFichaRemoto() {
        const panel = document.getElementById('panelRemoto');
        if (!panel) { nuevoRemotoMaestro(); return; }

        limpiarFormularioRemoto();
        remotoEnFicha = null;
        document.getElementById('remFichaNombre').textContent = 'Remoto nuevo';
        document.getElementById('remFichaSub').textContent = 'Llena los datos y aprieta Guardar cambios';
        const borrar = document.getElementById('remFichaBorrar');
        if (borrar) borrar.disabled = true;

        pintarFichaRemoto({});
        panel.classList.add('abierto');
        panel.setAttribute('aria-hidden', 'false');

        const suc = document.getElementById('remf_asignado_2');
        if (suc) suc.focus();
    }

    function cerrarFichaRemoto() {
        const panel = document.getElementById('panelRemoto');
        if (!panel) return;
        panel.classList.remove('abierto');
        panel.setAttribute('aria-hidden', 'true');
    }

    function eliminarDesdeLaFichaRemoto() {
        if (!remotoEnFicha) {
            alert('Este remoto todavía no está guardado, así que no hay nada que borrar.');
            return;
        }
        confirmarEliminarDesdeCrud();
    }

    /* Guardar desde la ficha: el servidor pide usuario y servidor, así que se
       avisa antes de mandar. */
    function confirmarGuardarFichaRemoto(event) {
        const usuario = document.getElementById('remf_usuario');
        const servidor = document.getElementById('remf_servidor');

        if (!usuario || String(usuario.value || '').trim() === '') {
            event.preventDefault();
            alert('Falta el usuario nuevo: es el nombre con el que entra al remoto.');
            usuario && usuario.focus();
            return false;
        }
        if (!servidor || String(servidor.value || '').trim() === '') {
            event.preventDefault();
            alert('Falta el servidor (TS1 … TS7).');
            servidor && servidor.focus();
            return false;
        }

        const nombre = document.getElementById('remf_asignado_1').value || 'sin persona';
        if (!confirm('¿Guardar los cambios de este remoto?\n\n' + usuario.value + ' · ' + servidor.value + ' · ' + nombre)) {
            event.preventDefault();
            return false;
        }
        return true;
    }

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') cerrarFichaRemoto();
    });

    /*
       Misma regla que en usuarios.php, equipos.php e impresoras.php: el maestro
       se baja hasta quedar a la altura de la tabla, pero solo con lo que sobre.
       Si el formulario es largo y no alcanza, se queda arriba.
    */
    function alinearMaestroRemotos() {
        const col = document.querySelector('.page-content .form-column');
        const caja = col ? col.querySelector('.box') : null;
        const form = document.getElementById('formRemoto');
        /* Acá el listado arranca con su propia caja (título, buscador y después
           la tabla), así que la referencia es esa caja: las dos quedan partiendo
           a la misma altura. */
        const referencia = document.querySelector('.table-column > .box');
        if (!col || !caja || !form || !referencia) return;

        col.style.paddingTop = '0px';
        const dif = Math.round(referencia.getBoundingClientRect().top - col.getBoundingClientRect().top);
        if (dif <= 0) return;

        const necesita = caja.clientHeight + (form.scrollHeight - form.clientHeight);
        const sobra = Math.round(col.clientHeight - necesita);
        col.style.paddingTop = Math.max(0, Math.min(dif, sobra)) + 'px';
    }

    document.addEventListener('DOMContentLoaded', alinearMaestroRemotos);
    window.addEventListener('load', alinearMaestroRemotos);
    window.addEventListener('resize', alinearMaestroRemotos);

    function editarConConfirmacion(d, row) {
        editar(d, row);
    }

    function editar(d, row) {
        marcarFilaSeleccionada(row || null);

        document.getElementById('rem_id').value = d.id || '';
        document.getElementById('escritorio_remoto_id').value = '';
        const selectorRemotoLibre = document.getElementById('selector_remoto_libre');
        if (selectorRemotoLibre) selectorRemotoLibre.value = '';
        limpiarUsuarioAsignado();

        document.getElementById('rem_usuario').value = d.usuario || '';
        setSelectValue('rem_servidor', d.servidor || '');
        document.getElementById('rem_tipo').value = d.tipo_conexion || '';
        document.getElementById('rem_usu_sap').value = d.usuario_sap || '';
        document.getElementById('rem_clave_remoto').value = d.clave_remoto || '';
        document.getElementById('rem_clave_sap').value = d.clave_sap || '';
        document.getElementById('rem_asig1').value = d.asignado_1 || '';
        document.getElementById('rem_asig2').value = d.asignado_2 || '';
        document.getElementById('rem_asig3').value = d.asignado_3 || '';

        credencialSeleccionada = d;
        renderUsuariosCredencial(d);

        const preview = document.getElementById('preview_remoto_libre');
        if (preview) {
            preview.style.display = 'none';
            preview.innerHTML = '';
        }

        const btnEliminar = document.getElementById('btnEliminarCrud');
        if (btnEliminar) btnEliminar.style.display = 'inline-flex';

        textoMaestroRemoto(d);

        document.querySelector('.form-column').scrollTo({top: 0, behavior: 'smooth'});
    }

    function confirmarGuardarRemoto(event) {
        if (submitRemotoPermitido) {
            submitRemotoPermitido = false;
            return true;
        }

        event.preventDefault();

        const id = document.getElementById('rem_id').value || '';
        const sucursal = document.getElementById('rem_asig2').value || 'Sin sucursal';
        const nombre = document.getElementById('rem_asig1').value || 'Sin nombre';
        const cargo = document.getElementById('rem_tipo').value || 'Sin cargo';
        const usuario = document.getElementById('rem_usuario').value || 'Sin usuario nuevo';
        const servidor = document.getElementById('rem_servidor').value || 'Sin servidor';
        const ip = document.getElementById('rem_asig3').value || 'Sin IP';
        const accion = id ? 'modificar' : 'crear';

        const info = document.getElementById('guardarRemotoInfo');
        if (info) {
            info.innerHTML = `<b>${escapeHtml(sucursal)} · ${escapeHtml(nombre)}</b><br>cargo: ${escapeHtml(cargo)}<br>Usuario Nuevo: ${escapeHtml(usuario)} · ${escapeHtml(servidor)}<br>ip del servidor: ${escapeHtml(ip)}<br>Acción: ${escapeHtml(accion)}`;
        }

        const modal = document.getElementById('modalGuardarRemoto');
        if (modal) modal.style.display = 'flex';
        return false;
    }

    function cerrarGuardarRemoto() {
        const modal = document.getElementById('modalGuardarRemoto');
        if (modal) modal.style.display = 'none';
    }

    function guardarRemotoConfirmado() {
        cerrarGuardarRemoto();
        submitRemotoPermitido = true;
        document.getElementById('formRemoto').submit();
    }

    function confirmarEliminarDesdeCrud() {
        const id = document.getElementById('rem_id').value || '';
        if (!id) {
            alert('Primero selecciona un remoto desde el listado para poder eliminarlo.');
            return;
        }

        const usuario = document.getElementById('rem_usuario').value || 'Sin usuario remoto';
        const servidor = document.getElementById('rem_servidor').value || 'Sin servidor';
        const asignado = document.getElementById('rem_asig1').value || 'Sin usuario asignado';

        const info = document.getElementById('eliminarRemotoInfo');
        if (info) {
            info.innerHTML = `${escapeHtml(usuario)} · ${escapeHtml(servidor)}<br>Asignado a: ${escapeHtml(asignado)}`;
        }

        const titulo = document.querySelector('#modalEliminarRemoto .modal-box h2');
        const texto = document.querySelector('#modalEliminarRemoto .modal-box p');
        if (titulo) titulo.textContent = '¿Eliminar remoto?';
        if (texto) texto.textContent = 'Esta acción eliminará la credencial desde el listado de remotos.';

        const link = document.getElementById('linkEliminarRemoto');
        if (link) {
            link.href = 'remotos.php?delete=' + encodeURIComponent(id);
            link.innerHTML = '<i class="fas fa-trash"></i> Sí, eliminar';
        }

        const modal = document.getElementById('modalEliminarRemoto');
        if (modal) modal.style.display = 'flex';
    }

    function cerrarEliminarRemoto() {
        const modal = document.getElementById('modalEliminarRemoto');
        if (modal) modal.style.display = 'none';
    }

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            cerrarGuardarRemoto();
            cerrarEliminarRemoto();
        }
    });
</script>
</body>
</html>
