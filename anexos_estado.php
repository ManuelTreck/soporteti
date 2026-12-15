<?php
/*
   EL ESTADO DE LOS ANEXOS, EN UN SOLO LUGAR
   La tabla anexos_maestro es la que manda: ahí vive si un anexo está ocupado o
   disponible. Las columnas se llaman estado_excel y nombre_excel porque el
   catálogo entró desde un CSV, pero el dato es de la base, no del archivo.

   Este archivo tiene las dos cosas que antes estaban escritas por separado en
   usuarios.php, mapa.php y registro_nuevo_usuarios.php, y por eso cada pantalla
   podía decir algo distinto:

     - anexoOcupadoPara()  : la regla de "está ocupado o está disponible".
     - sincronizarAnexos() : deja el maestro al día cuando un anexo se entrega o
                             se suelta, para que las dos pantallas digan lo mismo.

   Se incluye después de conexion.php.
*/

/* Solo los números: los anexos vienen del Excel con espacios y formatos raros. */
function numeroAnexo($valor): string {
    return preg_replace('/\D+/', '', (string)($valor ?? ''));
}

/*
   Lo que el catálogo guarda además, desde la planilla "Anexos Contact Center":

     numero      el número completo para llamar desde afuera (224853505).
     correos     los correos de quienes lo usan: con ellos se sabe quién es cada
                 persona del maestro de usuarios aunque el nombre venga escrito
                 distinto.
     compartido  1 si lo usan varias personas (recepciones, asistentes de una
                 sucursal). Un anexo compartido se le puede dar a cualquiera sin
                 quitárselo a los demás.

   nombre_excel se agranda: un anexo compartido lleva la lista de todos.
   Se revisa una sola vez por carga de página.
*/
function asegurarColumnasAnexos(PDO $pdo): void {
    static $hecho = false;
    if ($hecho) return;
    $hecho = true;
    try {
        $cols = [];
        foreach ($pdo->query("SHOW COLUMNS FROM anexos_maestro") as $c) $cols[$c['Field']] = $c;
        if (!$cols) return;
        if (!isset($cols['numero']))     $pdo->exec("ALTER TABLE anexos_maestro ADD COLUMN numero VARCHAR(30) DEFAULT NULL AFTER anexo");
        if (!isset($cols['correos']))    $pdo->exec("ALTER TABLE anexos_maestro ADD COLUMN correos TEXT DEFAULT NULL AFTER nombre_excel");
        if (!isset($cols['compartido'])) $pdo->exec("ALTER TABLE anexos_maestro ADD COLUMN compartido TINYINT(1) NOT NULL DEFAULT 0 AFTER estado_excel");
        if (isset($cols['nombre_excel']) && stripos((string)$cols['nombre_excel']['Type'], 'varchar(190)') !== false) {
            $pdo->exec("ALTER TABLE anexos_maestro MODIFY nombre_excel VARCHAR(1000) DEFAULT NULL");
        }
    } catch (Throwable $e) {
        /* Sin las columnas nuevas todo sigue como antes: un anexo, una persona. */
    }
}

/* Si ese anexo es compartido (lo usan varias personas). */
function anexoEsCompartido(PDO $pdo, $anexo): bool {
    $num = numeroAnexo($anexo);
    if ($num === '') return false;
    asegurarColumnasAnexos($pdo);
    try {
        $st = $pdo->prepare("SELECT compartido FROM anexos_maestro
                              WHERE CAST(TRIM(COALESCE(anexo, '')) AS UNSIGNED) = CAST(? AS UNSIGNED) LIMIT 1");
        $st->execute([$num]);
        return (int)$st->fetchColumn() === 1;
    } catch (Throwable $e) {
        return false;
    }
}

/*
   Quién tiene ese anexo en usuarios. Devuelve '' si no lo tiene nadie.
   Se compara por número para no pelear con espacios ni ceros adelante.
   Las personas bloqueadas no cuentan: si alguien ya no trabaja acá, su anexo tiene
   que volver a quedar disponible.
*/
function quienTieneElAnexo(PDO $pdo, $anexo): string {
    $num = numeroAnexo($anexo);
    if ($num === '') return '';

    try {
        $stmt = $pdo->prepare("
            SELECT TRIM(COALESCE(nombre, '')) AS nombre
            FROM usuarios
            WHERE TRIM(COALESCE(anexo, '')) <> ''
              AND CAST(TRIM(COALESCE(anexo, '')) AS UNSIGNED) = CAST(? AS UNSIGNED)
              AND TRIM(COALESCE(nombre, '')) <> ''
              AND (
                    bloqueado IS NULL
                    OR TRIM(bloqueado) = ''
                    OR LOWER(TRIM(bloqueado)) IN ('no', '0', 'activo')
              )
            ORDER BY nombre ASC
            LIMIT 1
        ");
        $stmt->execute([$num]);
        return trim((string)($stmt->fetchColumn() ?: ''));
    } catch (Throwable $e) {
        return '';
    }
}

/*
   Deja el maestro al día para los anexos que se pasan (los que se entregaron o se
   soltaron en el guardado). Si alguien lo tiene en usuarios queda OCUPADO con su
   nombre; si no lo tiene nadie queda LIBRE y sin nombre.

   Con esto, apenas se guarda en usuarios.php o en mapa.php las dos pantallas
   muestran lo mismo, porque las dos leen esta tabla.
*/
function sincronizarAnexos(PDO $pdo, array $anexos): void {
    $vistos = [];

    foreach ($anexos as $anexo) {
        $num = numeroAnexo($anexo);
        if ($num === '' || isset($vistos[$num])) continue;
        $vistos[$num] = true;

        try {
            /* Un compartido queda ocupado y con su lista de nombres tal cual: no
               es "de" la persona que se acaba de guardar. */
            if (anexoEsCompartido($pdo, $num)) {
                $pdo->prepare("UPDATE anexos_maestro SET estado_excel = 'OCUPADO'
                               WHERE CAST(TRIM(COALESCE(anexo, '')) AS UNSIGNED) = CAST(? AS UNSIGNED)")
                    ->execute([$num]);
                continue;
            }
            $quien = quienTieneElAnexo($pdo, $num);

            $stmt = $pdo->prepare("
                UPDATE anexos_maestro
                SET estado_excel = ?,
                    nombre_excel = ?
                WHERE CAST(TRIM(COALESCE(anexo, '')) AS UNSIGNED) = CAST(? AS UNSIGNED)
            ");
            $stmt->execute([
                $quien !== '' ? 'OCUPADO' : 'LIBRE',
                $quien,
                $num
            ]);
        } catch (Throwable $e) {
            /* Si el maestro no existe o cambia, el guardado del usuario no se
               bloquea: el anexo queda igual y se arregla al siguiente guardado. */
        }
    }
}

/*
   LE QUITA EL ANEXO A QUIEN LO TENGA, PARA PASÁRSELO A OTRA PERSONA

   Un anexo lo puede tener una sola persona. Cuando se reasigna, al anterior hay
   que dejárselo en blanco: si no, quedarían dos personas con el mismo anexo y el
   maestro no sabría de quién es.

   Se limpia el anexo y su MAC, que es del aparato del anexo. El celular, el
   modelo y la fecha de entrega NO se tocan: son del teléfono de la persona, que
   es otra cosa.

   Devuelve los nombres a los que se les quitó, para poder decirlo en pantalla.
*/
function quitarAnexoAOtros(PDO $pdo, $anexo, $nombreQueLoRecibe): array
{
    $num = numeroAnexo($anexo);
    if ($num === '') return [];
    /* Un anexo compartido lo usan varios a la vez: dárselo a uno no se lo quita
       a los demás. */
    if (anexoEsCompartido($pdo, $num)) return [];

    $quienRecibe = trim((string)($nombreQueLoRecibe ?? ''));
    $quitados = [];

    try {
        /* Primero se anota a quién se le va a quitar, para poder avisarlo. */
        $stmt = $pdo->prepare("
            SELECT TRIM(COALESCE(nombre, '')) AS nombre
            FROM usuarios
            WHERE TRIM(COALESCE(anexo, '')) <> ''
              AND CAST(TRIM(COALESCE(anexo, '')) AS UNSIGNED) = CAST(? AS UNSIGNED)
              AND LOWER(TRIM(COALESCE(nombre, ''))) <> LOWER(TRIM(?))
        ");
        $stmt->execute([$num, $quienRecibe]);
        while ($fila = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $nombre = trim((string)($fila['nombre'] ?? ''));
            if ($nombre !== '') $quitados[] = $nombre;
        }

        if ($quitados) {
            $stmt = $pdo->prepare("
                UPDATE usuarios
                SET anexo = '', mac_celular = ''
                WHERE TRIM(COALESCE(anexo, '')) <> ''
                  AND CAST(TRIM(COALESCE(anexo, '')) AS UNSIGNED) = CAST(? AS UNSIGNED)
                  AND LOWER(TRIM(COALESCE(nombre, ''))) <> LOWER(TRIM(?))
            ");
            $stmt->execute([$num, $quienRecibe]);
        }
    } catch (Throwable $e) {
        /* Si falla, no se corta el guardado: es mejor que el anexo quede un rato
           con dos dueños y se arregle al siguiente guardado, que perder el cambio. */
    }

    return $quitados;
}

/*
   EL AVISO DE QUE SE LE QUITÓ A OTRO, EN PALABRAS
   Queda como: "Se le quitó el anexo a Francisca Jaque."
*/
function avisoAnexoQuitado(array $quitados): string
{
    $quitados = array_values(array_filter($quitados));
    if (!$quitados) return '';
    if (count($quitados) === 1) return 'Se le quitó el anexo a ' . $quitados[0] . '.';

    $ultimo = array_pop($quitados);
    return 'Se le quitó el anexo a ' . implode(', ', $quitados) . ' y ' . $ultimo . '.';
}

/*
   La regla, una sola para todo el sistema: un anexo está ocupado si lo tiene
   alguien en usuarios, o si el maestro dice OCUPADO, o si el maestro trae a quién
   está entregado. El de la propia persona no cuenta como ocupado: es el suyo.

   Devuelve un arreglo con el estado listo para mostrar:
     ocupado => true/false
     usable  => true/false   (si se puede apretar)
     motivo  => texto en palabras simples
*/
function estadoAnexoParaMostrar(array $filaMaestro, string $quienEnUsuarios, string $nombrePersona): array {
    $enMaestro   = trim((string)($filaMaestro['nombre_excel'] ?? ''));
    $estado      = strtoupper(trim((string)($filaMaestro['estado_excel'] ?? '')));
    $quien       = trim($quienEnUsuarios);
    $persona     = trim($nombrePersona);

    $esDeLaPersona = $quien !== '' && $persona !== '' &&
                     mb_strtolower($quien, 'UTF-8') === mb_strtolower($persona, 'UTF-8');

    $ocupado = ($quien !== '' || $enMaestro !== '' || $estado === 'OCUPADO');
    /* Un compartido está en uso, pero se le puede dar a una persona más. */
    $compartido = !empty($filaMaestro['compartido']);
    $usable  = (!$ocupado || $esDeLaPersona || $compartido);

    if ($esDeLaPersona)      $motivo = 'es el de esta persona';
    elseif ($compartido)     $motivo = 'Compartido';
    elseif ($quien !== '')   $motivo = 'lo tiene ' . $quien;
    elseif ($ocupado)        $motivo = 'Ocupado';
    else                     $motivo = 'Disponible';

    return [
        'ocupado' => $ocupado,
        'usable' => $usable,
        'actual' => $esDeLaPersona,
        'motivo' => $motivo,
    ];
}
