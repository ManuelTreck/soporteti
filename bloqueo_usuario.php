<?php
/*
   QUÉ PASA CUANDO SE BLOQUEA A UNA PERSONA
   Bloquear es decir "esta persona ya no trabaja acá". Antes solo se marcaba la
   fila y todo lo que tenía quedaba tomado a su nombre, así que el anexo y el
   remoto no volvían a estar disponibles para nadie.

   Lo que se libera:
     - El ANEXO: se le quita y el maestro de anexos lo deja disponible.
     - El PC: el equipo queda sin usuario en el inventario y se anota en el
       historial del equipo. En la ficha de la persona se limpian los datos del PC.
     - El REMOTO: la credencial NO se borra de remotos, solo queda sin persona
       asignada, para que se pueda entregar a alguien más.

   Lo que se conserva a propósito:
     - SAP (usuario, clave y licencia) y el COTIZADOR quedan enlazados a la persona.
     - El correo con su clave, el celular y la impresora quedan como estaban.

   Se incluye después de conexion.php y de anexos_estado.php.
*/

/* La MAC sin separadores, para comparar contra equipos. */
function macKeyBloqueo($mac): string {
    return strtoupper(preg_replace('/[^A-F0-9]/i', '', (string)($mac ?? '')));
}

/*
   Libera lo que la persona tenía y devuelve en palabras qué se soltó, para poder
   avisarlo en pantalla. Recibe la fila de usuarios ANTES de bloquear.
*/
function liberarLoQueTeniaAlBloquear(PDO $pdo, array $antes): array {
    $rut     = trim((string)($antes['rut'] ?? ''));
    $nombre  = trim((string)($antes['nombre'] ?? ''));
    $anexo   = trim((string)($antes['anexo'] ?? ''));
    $mac     = trim((string)($antes['mac_asig'] ?? ''));
    $equipo  = trim((string)($antes['nombre_equipo'] ?? ''));
    $remoto  = trim((string)($antes['usuario_remoto'] ?? ''));
    $liberado = [];

    if ($rut === '') return $liberado;

    /* --- El anexo y su MAC: se le quitan a la persona --- */
    if ($anexo !== '') {
        try {
            $pdo->prepare("UPDATE usuarios SET anexo = '', mac_celular = '' WHERE rut = ?")->execute([$rut]);
            if (function_exists('sincronizarAnexos')) {
                sincronizarAnexos($pdo, [$anexo]);
            }
            $liberado[] = 'anexo ' . $anexo;
        } catch (Throwable $e) {
            // Si falla, el bloqueo igual queda hecho.
        }
    }

    /* --- El PC: queda libre en el inventario y se limpia en su ficha --- */
    if ($mac !== '') {
        try {
            $clave = macKeyBloqueo($mac);

            /* Qué decía el equipo antes, para el historial. */
            $stEq = $pdo->prepare("
                SELECT mac, nombre_equipo, usuario_asignado, sucursal_usuario, area_usuario
                FROM equipos
                WHERE UPPER(REPLACE(REPLACE(REPLACE(mac, ':', ''), '-', ''), ' ', '')) = ?
                LIMIT 1
            ");
            $stEq->execute([$clave]);
            $eqAntes = $stEq->fetch(PDO::FETCH_ASSOC) ?: [];

            $pdo->prepare("
                UPDATE equipos
                SET usuario_asignado = '', area_usuario = ''
                WHERE UPPER(REPLACE(REPLACE(REPLACE(mac, ':', ''), '-', ''), ' ', '')) = ?
            ")->execute([$clave]);

            /* Se anota en el historial del equipo, como cualquier desasignación. */
            if ($eqAntes) {
                try {
                    $pdo->prepare("
                        INSERT INTO equipos_historial_asignaciones
                            (equipo_mac, equipo_mac_key, equipo_nombre, usuario_anterior, usuario_nuevo,
                             sucursal_anterior, sucursal_nueva, area_anterior, area_nueva,
                             accion, origen, observacion, creado_en)
                        VALUES (?, ?, ?, ?, '', ?, ?, ?, '', 'Desasignación', 'usuarios.php',
                                'El usuario quedó bloqueado: el PC volvió a quedar libre.', NOW())
                    ")->execute([
                        $eqAntes['mac'] ?? $mac,
                        $clave,
                        $eqAntes['nombre_equipo'] ?? $equipo,
                        $eqAntes['usuario_asignado'] ?? $nombre,
                        $eqAntes['sucursal_usuario'] ?? '',
                        $eqAntes['sucursal_usuario'] ?? '',
                        $eqAntes['area_usuario'] ?? '',
                    ]);
                } catch (Throwable $e) {
                    // Sin historial el equipo igual queda liberado.
                }
            }

            /* En la ficha de la persona se limpian los datos del PC: ese computador
               ya no es suyo. Los mismos campos que se limpian al reasignar una MAC. */
            $pdo->prepare("
                UPDATE usuarios
                SET mac_asig = '', nombre_equipo = '', tipo_equipo = '', windows = '',
                    procesador = '', memoria = ''
                WHERE rut = ?
            ")->execute([$rut]);

            $liberado[] = 'PC ' . ($equipo !== '' ? $equipo : $mac);
        } catch (Throwable $e) {
            // El bloqueo no se cae por esto.
        }
    }

    /* --- El remoto: la credencial se queda, pero sin persona asignada --- */
    if ($nombre !== '') {
        try {
            $stRem = $pdo->prepare("
                SELECT id, usuario
                FROM remotos
                WHERE LOWER(TRIM(COALESCE(asignado_1, ''))) = LOWER(TRIM(?))
            ");
            $stRem->execute([$nombre]);
            $suyos = $stRem->fetchAll(PDO::FETCH_ASSOC);

            if ($suyos) {
                $pdo->prepare("
                    UPDATE remotos
                    SET asignado_1 = ''
                    WHERE LOWER(TRIM(COALESCE(asignado_1, ''))) = LOWER(TRIM(?))
                ")->execute([$nombre]);

                foreach ($suyos as $r) {
                    $liberado[] = 'remoto ' . trim((string)($r['usuario'] ?? ''));
                }
            }

            /* En su ficha también se limpia el acceso remoto, para que un guardado
               posterior no le vuelva a tomar la credencial. SAP y cotizador quedan. */
            if ($remoto !== '' || $suyos) {
                $pdo->prepare("
                    UPDATE usuarios
                    SET usuario_remoto = '', servidor = '', clave_remoto = ''
                    WHERE rut = ?
                ")->execute([$rut]);
            }
        } catch (Throwable $e) {
            // Igual queda bloqueado.
        }
    }

    return $liberado;
}

/* ¿Este valor de "bloqueado" significa que está bloqueado? */
function estaBloqueadoValor($valor): bool {
    return in_array(strtolower(trim((string)($valor ?? ''))), ['si', 'sí', 's', '1', 'true', 'bloqueado', 'bloqueada'], true);
}

/* La fila que se necesita para saber qué liberar. */
function usuarioAntesDeBloquear(PDO $pdo, $rut): array {
    try {
        $st = $pdo->prepare("
            SELECT rut, nombre, anexo, mac_asig, nombre_equipo, usuario_remoto, bloqueado
            FROM usuarios
            WHERE rut = ?
            LIMIT 1
        ");
        $st->execute([$rut]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}
