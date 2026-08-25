<?php
/* =========================================================================
   EL MOTOR DEL TABLERO (tareas y compras)

   Acá vive todo lo que comparten los dos tableros: la tabla index_tareas, el
   reloj de cada fila, el cambio de estado, el borrado de las terminadas y la
   puesta al día sola cada medio minuto. Las filas se separan por la columna
   tipo ('tarea' o 'compra').

   Lo único que NO está acá es la maqueta: cada página dibuja su propia grilla
   con sus rótulos y sus anchos, porque el tablero de tareas vive en la portada
   y el de compras dentro de Gestión de compras.

   Cómo se usa en una página:

       require 'tablero_lib.php';
       tableroAtenderPeticiones($pdo, 'gestion_compras.php');   // antes de imprimir nada
       $filas = tableroCargarFilas($pdo, 'compra');
       ...
       <style> <?php tableroEstilos(); ?> </style>
       ... la grilla ...
       <script> <?php tableroScript('gestion_compras.php'); ?> </script>
   ========================================================================= */

/* Si dos archivos lo piden, se carga una sola vez. */
if (defined('TABLERO_LIB_CARGADO')) { return; }
define('TABLERO_LIB_CARGADO', true);

/* Cuánto dura una tarea terminada antes de borrarse sola. Se cuenta desde que se
   pasó a la columna Listo. Para cambiarlo, se cambia este número nomás. */
const HORAS_BORRA_TAREA_LISTA = 10;

function asegurarTablaIndexTareas(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `index_tareas` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `titulo` VARCHAR(255) NOT NULL,
            `descripcion` TEXT DEFAULT NULL,
            `encargado` VARCHAR(120) NOT NULL DEFAULT '',
            `para_quien` VARCHAR(120) NOT NULL DEFAULT '',
            /* Los estados de una compra. El tablero de tareas usa solo tres:
               orden_compra y cancelado son propios de Gestión de compras. */
            `estado` ENUM('por_hacer','en_curso','orden_compra','listo','cancelado') NOT NULL DEFAULT 'por_hacer',
            /* Las tareas y las compras viven en la misma tabla y comparten el
               motor (el reloj, los estados, el borrado). Se separan al mostrarlas. */
            `tipo` ENUM('tarea','compra') NOT NULL DEFAULT 'tarea',
            `creada_por` VARCHAR(120) NOT NULL DEFAULT '',
            `segundos_trabajados` INT NOT NULL DEFAULT 0,
            `en_curso_desde` DATETIME DEFAULT NULL,
            `creado_en` DATETIME DEFAULT CURRENT_TIMESTAMP,
            `actualizado_en` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY `idx_estado` (`estado`),
            KEY `idx_actualizado` (`actualizado_en`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* La tabla ya existía sin estas dos columnas: se agregan sin perder lo que
       hay. Las tareas viejas quedan sin encargado y se ve como "Sin asignar". */
    try {
        $columnas = [];
        foreach ($pdo->query("SHOW COLUMNS FROM index_tareas") as $col) {
            $columnas[] = $col['Field'] ?? '';
        }
        /* La tabla ya existía con menos estados: se agregan los nuevos sin perder
           nada. Solo se cambia si de verdad falta, para no correr un ALTER cada vez
           que se abre una página. */
        try {
            $def = '';
            foreach ($pdo->query("SHOW COLUMNS FROM index_tareas LIKE 'estado'") as $col) {
                $def = (string)($col['Type'] ?? '');
            }
            if ($def !== '' && (strpos($def, 'orden_compra') === false || strpos($def, 'cancelado') === false)) {
                $pdo->exec("ALTER TABLE index_tareas MODIFY COLUMN `estado` ENUM('por_hacer','en_curso','orden_compra','listo','cancelado') NOT NULL DEFAULT 'por_hacer'");
            }
        } catch (Throwable $e) {
            /* Sin permiso para alterar, el tablero sigue con los tres de antes. */
        }

        if (!in_array('tipo', $columnas, true)) {
            $pdo->exec("ALTER TABLE index_tareas ADD COLUMN `tipo` ENUM('tarea','compra') NOT NULL DEFAULT 'tarea' AFTER `estado`");
        }
        if (!in_array('encargado', $columnas, true)) {
            $pdo->exec("ALTER TABLE index_tareas ADD COLUMN `encargado` VARCHAR(120) NOT NULL DEFAULT '' AFTER `titulo`");
        }
        if (!in_array('para_quien', $columnas, true)) {
            $pdo->exec("ALTER TABLE index_tareas ADD COLUMN `para_quien` VARCHAR(120) NOT NULL DEFAULT '' AFTER `encargado`");
        }
        /* Quién escribió la tarea. Sale de la sesión, así que no hay que elegirlo:
           ahora cada persona entra con su propio usuario. Las tareas de antes
           quedan sin este dato y la tarjeta no muestra nada. */
        if (!in_array('creada_por', $columnas, true)) {
            $pdo->exec("ALTER TABLE index_tareas ADD COLUMN `creada_por` VARCHAR(120) NOT NULL DEFAULT '' AFTER `estado`");
        }
        /* El detalle de la tarea: se escribe al crearla y se lee pasando el mouse
           por encima de la tarjeta. Las tareas de antes quedan sin descripción. */
        if (!in_array('descripcion', $columnas, true)) {
            $pdo->exec("ALTER TABLE index_tareas ADD COLUMN `descripcion` TEXT DEFAULT NULL AFTER `titulo`");
        }
        /* El tiempo que se le ha dedicado: los segundos ya juntados y, si está en
           curso, desde cuándo va corriendo. Con eso el reloj se pausa al volver a
           Por hacer y sigue donde quedó al pasarla de nuevo a En curso. */
        if (!in_array('segundos_trabajados', $columnas, true)) {
            $pdo->exec("ALTER TABLE index_tareas ADD COLUMN `segundos_trabajados` INT NOT NULL DEFAULT 0");
        }
        if (!in_array('en_curso_desde', $columnas, true)) {
            $pdo->exec("ALTER TABLE index_tareas ADD COLUMN `en_curso_desde` DATETIME DEFAULT NULL");
        }
    } catch (Throwable $e) {
        // Sin permiso para alterar la tabla el tablero sigue funcionando sin esos datos.
    }
}

/*
   LOS ESTADOS, EN UN SOLO LUGAR
   ESTADOS_TABLERO   los estados que acepta la base.
   ESTADOS_CORRIENDO los que hacen correr el reloj: mientras se cotiza y mientras
                     se espera la orden de compra, la compra sigue en manos de uno.
                     Al quedar Comprada o Cancelada el reloj se detiene.
*/
function estadosTablero(): array {
    return ['por_hacer', 'en_curso', 'orden_compra', 'listo', 'cancelado'];
}

function estadosConRelojCorriendo(): array {
    return ['en_curso', 'orden_compra'];
}

function labelEstadoTareaIndex(string $estado): string {
    $map = [
        'por_hacer' => 'Por hacer',
        'en_curso' => 'En curso',
        'listo' => 'Terminada'
    ];
    return $map[$estado] ?? 'Por hacer';
}

/*
   Las tareas terminadas se borran solas a las 10 horas de haberse pasado a Listo.
   El reloj es actualizado_en, que la base cambia cada vez que la tarea se mueve.
   Se limpia al abrir la portada: no hace falta ninguna tarea programada.
*/
function borrarTareasListasVencidas(PDO $pdo): int {
    try {
        $stmt = $pdo->prepare("
            DELETE FROM index_tareas
            WHERE estado = 'listo'
              AND actualizado_en IS NOT NULL
              AND actualizado_en < (NOW() - INTERVAL ? HOUR)
        ");
        $stmt->execute([HORAS_BORRA_TAREA_LISTA]);
        return $stmt->rowCount();
    } catch (Throwable $e) {
        return 0;
    }
}

/* Las horas que le quedan a una tarea terminada las calcula la base, no PHP: acá
   los dos relojes no marcan la misma hora y el aviso salía corrido. Se usa el
   mismo reloj con el que se borran. */

/*
   EL RELOJ DE LA TAREA
   Se guardan dos cosas: los segundos ya juntados y desde cuándo va corriendo la
   vuelta actual. Al pasarla a En curso empieza a correr; al sacarla de En curso se
   suma lo que corrió y se detiene. Así retoma donde quedó y nunca se reinicia.
   La hora la pone la base, que es el mismo reloj con el que se compara después.
*/
function cambiarEstadoTareaConReloj(PDO $pdo, int $id, string $estadoNuevo): bool {
    if ($id <= 0 || !in_array($estadoNuevo, estadosTablero(), true)) return false;

    try {
        $st = $pdo->prepare("SELECT estado, en_curso_desde FROM index_tareas WHERE id = ? LIMIT 1");
        $st->execute([$id]);
        $antes = $st->fetch(PDO::FETCH_ASSOC);
        if (!$antes) return false;

        $iba = trim((string)($antes['en_curso_desde'] ?? '')) !== '';

        $deberiaCorrer = in_array($estadoNuevo, estadosConRelojCorriendo(), true);

        if ($deberiaCorrer && !$iba) {
            /* Arranca o retoma: se marca desde cuándo corre esta vuelta. */
            $pdo->prepare("UPDATE index_tareas SET estado = ?, en_curso_desde = NOW() WHERE id = ?")
                ->execute([$estadoNuevo, $id]);
        } elseif (!$deberiaCorrer && $iba) {
            /* Se pausa: lo que corrió se suma a lo que ya tenía juntado. */
            $pdo->prepare("
                UPDATE index_tareas
                SET estado = ?,
                    segundos_trabajados = segundos_trabajados + GREATEST(0, TIMESTAMPDIFF(SECOND, en_curso_desde, NOW())),
                    en_curso_desde = NULL
                WHERE id = ?
            ")->execute([$estadoNuevo, $id]);
        } else {
            $pdo->prepare("UPDATE index_tareas SET estado = ? WHERE id = ?")->execute([$estadoNuevo, $id]);
        }

        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/*
   El tiempo en palabras cortas: 9s · 1m 05s · 27h 46m 09s.
   Los segundos van siempre, hasta en las tareas de muchas horas: el reloj corre a
   la vista y si no se ven los segundos parece congelado, porque el número solo
   cambiaría una vez por minuto.
*/
function tiempoTareaEnPalabras($segundos): string {
    $s = max(0, (int)$segundos);
    if ($s < 60) return $s . 's';

    $dosCifras = fn($n) => str_pad((string)$n, 2, '0', STR_PAD_LEFT);

    $m = intdiv($s, 60);
    if ($m < 60) return $m . 'm ' . $dosCifras($s % 60) . 's';

    $h = intdiv($m, 60);
    return $h . 'h ' . $dosCifras($m % 60) . 'm ' . $dosCifras($s % 60) . 's';
}

/*
   DEJAR LA TABLA LISTA
   Se llama una vez al abrir la página: crea la tabla si no está, le agrega las
   columnas que falten y borra las terminadas que ya cumplieron sus horas. Así no
   hace falta ninguna tarea programada.
*/
function tableroPreparar(PDO $pdo): void
{
    try {
        asegurarTablaIndexTareas($pdo);
        borrarTareasListasVencidas($pdo);
    } catch (Throwable $e) {
        // Sin permiso para crear la tabla el tablero se muestra vacío sin romper la página.
    }
}

/*
   LAS PETICIONES DEL TABLERO
   Se llama al principio de la página, antes de imprimir nada, porque estas tres
   responden y cortan: dos devuelven JSON y la tercera redirige.

   $pagina es a dónde se vuelve después de guardar (por ejemplo 'index.php' o
   'gestion_compras.php'). Se le pega el ancla del tablero desde donde se
   apretó, así la pantalla queda mirando el tablero correcto.
*/
function tableroAtenderPeticiones(PDO $pdo, string $pagina): void
{
    /* Cómo van las filas, para poner la pantalla al día sin recargar. */
    if (isset($_GET['action']) && $_GET['action'] === 'tiempos_tareas') {
        header('Content-Type: application/json; charset=utf-8');
        try {
            asegurarTablaIndexTareas($pdo);
            $st = $pdo->query("
                SELECT id, estado,
                       segundos_trabajados
                           + CASE WHEN en_curso_desde IS NULL THEN 0
                                  ELSE GREATEST(0, TIMESTAMPDIFF(SECOND, en_curso_desde, NOW())) END AS segundos,
                       CASE WHEN en_curso_desde IS NULL THEN 0 ELSE 1 END AS corriendo
                FROM index_tareas
            ");
            $tareas = [];
            while ($t = $st->fetch(PDO::FETCH_ASSOC)) {
                $tareas[] = [
                    'id' => (int)$t['id'],
                    'estado' => (string)$t['estado'],
                    'segundos' => (int)$t['segundos'],
                    'corriendo' => (int)$t['corriendo'] === 1,
                ];
            }
            echo json_encode(['ok' => true, 'tareas' => $tareas], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            echo json_encode(['ok' => false, 'tareas' => []], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    /* Se cambió el estado en la celda: se mueve y el reloj arranca o se pausa. */
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['task_action']) && $_POST['task_action'] === 'move_ajax') {
        header('Content-Type: application/json; charset=utf-8');
        try {
            asegurarTablaIndexTareas($pdo);
            $idTarea = (int)($_POST['id_tarea'] ?? 0);
            $estadoTarea = trim((string)($_POST['estado_tarea'] ?? ''));
            if ($idTarea <= 0 || !in_array($estadoTarea, estadosTablero(), true)) {
                throw new Exception('Datos inválidos.');
            }
            cambiarEstadoTareaConReloj($pdo, $idTarea, $estadoTarea);

            /* Se devuelve el tiempo al día, para que la fila lo muestre sin recargar. */
            $stTiempo = $pdo->prepare("
                SELECT segundos_trabajados
                       + CASE WHEN en_curso_desde IS NULL THEN 0
                              ELSE GREATEST(0, TIMESTAMPDIFF(SECOND, en_curso_desde, NOW())) END AS segundos,
                       CASE WHEN en_curso_desde IS NULL THEN 0 ELSE 1 END AS corriendo
                FROM index_tareas WHERE id = ? LIMIT 1
            ");
            $stTiempo->execute([$idTarea]);
            $tiempo = $stTiempo->fetch(PDO::FETCH_ASSOC) ?: ['segundos' => 0, 'corriendo' => 0];

            echo json_encode([
                'ok' => true,
                'segundos' => (int)$tiempo['segundos'],
                'corriendo' => (int)$tiempo['corriendo'] === 1,
                'tiempo' => tiempoTareaEnPalabras($tiempo['segundos']),
            ], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    /* Agregar, mover sin JavaScript, y borrar. */
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['task_action'])) {
        $anclaTablero = '#tablero-tareas';
        try {
            asegurarTablaIndexTareas($pdo);
            $taskAction = trim((string)($_POST['task_action'] ?? ''));

            /* Después de guardar se vuelve al tablero desde donde se apretó. */
            $anclaTablero = (trim((string)($_POST['tipo_tarea'] ?? '')) === 'compra')
                ? '#tablero-compras'
                : '#tablero-tareas';

            if ($taskAction === 'add') {
                $tituloTarea = trim((string)($_POST['titulo_tarea'] ?? ''));
                $paraQuienTarea = trim((string)($_POST['para_quien_tarea'] ?? ''));
                $descripcionTarea = trim((string)($_POST['descripcion_tarea'] ?? ''));
                if ($tituloTarea !== '') {
                    /* El encargado sale de la sesión: es quien está conectado. No se
                       pregunta ni se puede cambiar, así la fila queda siempre a nombre
                       de quien la escribió. */
                    $quienCrea = trim((string)($_SESSION['nombre_usuario'] ?? ($_SESSION['usuario_codigo'] ?? '')));

                    /* De qué tablero viene: el de tareas o el de compras. */
                    $tipoTarea = ($anclaTablero === '#tablero-compras') ? 'compra' : 'tarea';
                    $stmt = $pdo->prepare("INSERT INTO index_tareas (titulo, descripcion, encargado, para_quien, estado, tipo, creada_por) VALUES (?, ?, ?, ?, 'por_hacer', ?, ?)");
                    $stmt->execute([
                        mb_substr($tituloTarea, 0, 255),
                        $descripcionTarea !== '' ? mb_substr($descripcionTarea, 0, 1000) : null,
                        mb_substr($quienCrea, 0, 120),
                        mb_substr($paraQuienTarea, 0, 120),
                        $tipoTarea,
                        mb_substr($quienCrea, 0, 120)
                    ]);
                }
            }

            if ($taskAction === 'move') {
                $idTarea = (int)($_POST['id_tarea'] ?? 0);
                $estadoTarea = trim((string)($_POST['estado_tarea'] ?? ''));
                cambiarEstadoTareaConReloj($pdo, $idTarea, $estadoTarea);
            }

            if ($taskAction === 'delete') {
                $idTarea = (int)($_POST['id_tarea'] ?? 0);
                if ($idTarea > 0) {
                    $stmt = $pdo->prepare("DELETE FROM index_tareas WHERE id = ?");
                    $stmt->execute([$idTarea]);
                }
            }
        } catch (Throwable $e) {
            // No bloquea la página si falla una acción del tablero.
        }

        header('Location: ' . $pagina . $anclaTablero);
        exit;
    }
}

/*
   LAS FILAS DE UN TABLERO, LISTAS PARA DIBUJAR
   Devuelve las tres listas ('por_hacer', 'en_curso', 'listo') del tipo que se
   pida. Cada fila trae ya calculado el tiempo dedicado (lo juntado más lo que va
   corriendo), si el reloj corre y cuántas horas le quedan antes de borrarse.
*/
function tableroCargarFilas(PDO $pdo, string $tipo): array
{
    $filas = [
        'por_hacer' => [],
        'en_curso' => [],
        'orden_compra' => [],
        'listo' => [],
        'cancelado' => []
    ];

    $tipo = ($tipo === 'compra') ? 'compra' : 'tarea';

    try {
        $stmt = $pdo->prepare("
            SELECT id, titulo, descripcion, encargado, para_quien, estado, tipo, creada_por, creado_en, actualizado_en,
                   GREATEST(0, CEIL(TIMESTAMPDIFF(SECOND, NOW(),
                       actualizado_en + INTERVAL " . (int)HORAS_BORRA_TAREA_LISTA . " HOUR) / 3600)) AS horas_restantes,
                   /* El tiempo dedicado: lo juntado más lo que va corriendo ahora. */
                   segundos_trabajados
                       + CASE WHEN en_curso_desde IS NULL THEN 0
                              ELSE GREATEST(0, TIMESTAMPDIFF(SECOND, en_curso_desde, NOW())) END AS segundos_totales,
                   CASE WHEN en_curso_desde IS NULL THEN 0 ELSE 1 END AS reloj_corriendo
            FROM index_tareas
            WHERE tipo = ?
            ORDER BY
                FIELD(estado, 'por_hacer','en_curso','orden_compra','listo','cancelado'),
                actualizado_en DESC,
                id DESC
        ");
        $stmt->execute([$tipo]);
        while ($t = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $estado = trim((string)($t['estado'] ?? 'por_hacer'));
            if (!isset($filas[$estado])) $estado = 'por_hacer';
            $filas[$estado][] = $t;
        }
    } catch (Throwable $e) {
        // Si la consulta falla el tablero se muestra vacío sin romper la página.
    }

    return $filas;
}

/*
   LAS FILAS EN EL ORDEN EN QUE SE MUESTRAN
   Primero lo que está en curso, después lo pendiente y al final lo terminado.
*/
function tableroEnOrden(array $filas): array
{
    return array_merge(
        $filas['en_curso'] ?? [],
        $filas['orden_compra'] ?? [],
        $filas['por_hacer'] ?? [],
        $filas['listo'] ?? [],
        $filas['cancelado'] ?? []
    );
}

/* Cuántas quedan sin terminar: es el número que va al lado del título. */
function tableroPendientes(array $filas): int
{
    return count($filas['por_hacer'] ?? [])
         + count($filas['en_curso'] ?? [])
         + count($filas['orden_compra'] ?? []);
}
/* El CSS del tablero. Va dentro del <style> de la página. */
function tableroEstilos(): void
{
    ?>
        /* =========================================================
           EL FORMULARIO PARA AGREGAR UNA TAREA
           Los tres campos en una sola línea, con su rótulo arriba. El botón
           aparece recién cuando hay algo escrito en "Tarea".
           ========================================================= */
        /* Todo junto: la fila del formulario pegada al listado, sin aire de sobra. */
        #tablero-tareas .panel-body,.tablero-cuerpo{padding-top:13px;}
        .task-add-form{display:flex;flex-wrap:wrap;align-items:flex-end;gap:8px;margin-bottom:9px;}
        .task-campo{display:flex;flex-direction:column;gap:3px;flex:1 1 150px;min-width:0;}
        .task-campo-ancho{flex:2 1 220px;}
        .task-campo>span{font-size:9.5px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;color:#3f4854;}
        .task-campo>span small{font-size:9px;font-weight:800;color:#6b7583;text-transform:none;letter-spacing:0;}
        .task-campo input{
            width:100%;height:34px;border:1px solid #cfd5db;border-radius:10px;padding:0 12px;
            font-family:inherit;font-size:12px;font-weight:800;color:#111;background:#fff;outline:none;
        }
        .task-campo input::placeholder{color:#8a939d;font-weight:700;}
        .task-campo input:focus{border-color:var(--yellow);box-shadow:0 0 0 3px rgba(255,193,7,.14);}
        .btn-agregar-tablero{
            height:34px;padding:0 16px;border:0;border-radius:10px;background:var(--yellow);color:#111;
            font-family:inherit;font-size:11.5px;font-weight:900;cursor:pointer;
            display:inline-flex;align-items:center;gap:6px;white-space:nowrap;flex:0 0 auto;
        }
        /* Mientras no haya nada escrito el botón no está: sin esto la regla de
           arriba le gana al hidden y el botón se queda siempre puesto. */
        .btn-agregar-tablero[hidden]{display:none;}
        .btn-agregar-tablero:hover{background:#e0a800;}
        @media (max-width:900px){
            .task-campo,.task-campo-ancho{flex:1 1 100%;}
            .btn-agregar-tablero{width:100%;justify-content:center;}
        }

        /* =========================================================
           EL CUADRITO DE LA DESCRIPCIÓN
           Sale al pasar el mouse por la fila y sigue al cursor. Va pegado al body,
           por eso lleva position:fixed: así el scroll del listado no lo corta.
           ========================================================= */
        .pop-desc{
            position:fixed;left:0;top:0;z-index:9999;max-width:290px;
            background:#111;color:#fff;border:1px solid #2b2b2b;border-left:3px solid var(--yellow);
            border-radius:10px;padding:8px 11px;box-shadow:0 12px 28px rgba(0,0,0,.30);
            opacity:0;visibility:hidden;transform:translateY(4px);pointer-events:none;
            transition:opacity .12s ease,transform .12s ease;
        }
        .pop-desc.visible{opacity:1;visibility:visible;transform:translateY(0);}
        .pop-desc-titulo{display:block;font-size:9px;font-weight:900;text-transform:uppercase;letter-spacing:.4px;color:var(--yellow);margin-bottom:3px;}
        .pop-desc-texto{display:block;font-size:11.5px;font-weight:700;line-height:1.45;white-space:normal;}

        /* =========================================================
           LA GRILLA DE LOS TABLEROS (tareas y compras)
           La misma plantilla del resto del sistema: cabecera negra pegada arriba,
           un dato por celda y filas de una línea. Ocupa mucho menos que el tablero
           de tarjetas que había antes.
           Las dos grillas comparten estas reglas: el tablero de compras es el mismo
           motor (el reloj, los estados, el borrado) con otros rótulos.
           ========================================================= */
        /* El listado scrollea dentro, así la portada no se estira. */
        .tareas-scroll{max-height:360px;overflow-y:auto;overflow-x:auto;border:1px solid #e9edf2;border-radius:12px;scrollbar-gutter:stable;}
        .tareas-scroll::-webkit-scrollbar{width:8px;height:8px;}
        .tareas-scroll::-webkit-scrollbar-track{background:transparent;}
        .tareas-scroll::-webkit-scrollbar-thumb{background:#d8dde3;border-radius:99px;border:2px solid #fff;}

        .tabla-tablero{width:100%;min-width:680px;border-collapse:collapse;table-layout:fixed;font-size:12px;}
        /* Cuando el tablero va en una columna angosta se le baja el ancho mínimo
           y se le quita relleno al reloj y al botón de borrar. */
        .tabla-tablero.angosta{min-width:430px;}
        .tabla-tablero.angosta .col-tiempo,.tabla-tablero.angosta .col-borrar{padding-left:2px;padding-right:2px;}
        .tabla-tablero thead{position:sticky;top:0;z-index:6;}
        .tabla-tablero thead th{
            background:#111;color:#fff;height:30px;padding:4px 10px;font-size:10px;font-weight:900;
            text-transform:uppercase;letter-spacing:.3px;text-align:left;border:1px solid #2b2b2b;
            border-bottom:2px solid var(--yellow);white-space:nowrap;
        }
        .tabla-tablero tbody tr{background:#fff;}
        .tabla-tablero tbody tr:nth-child(even){background:#fafbfc;}
        .tabla-tablero tbody tr:hover td{background:#fff8e1;}
        .tabla-tablero tbody td{
            height:30px;padding:3px 10px;border:1px solid #e9edf2;vertical-align:middle;
            font-size:12px;font-weight:700;color:#111;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;
        }
        .tabla-tablero .col-num{text-align:right;color:#9aa3ad;font-weight:700;background:#f4f6f8;padding-left:6px;padding-right:6px;}
        .tabla-tablero thead .col-num{color:#fff;background:#111;text-align:left;}
        .tabla-tablero tbody tr:hover .col-num{background:#f3e7c0;}
        .tabla-tablero .col-tarea b{font-weight:900;}
        .tabla-tablero .vacio{color:#c4cad1;font-weight:700;}
        .fila-vacia-tareas td{text-align:center;color:#888;font-weight:900;padding:26px 10px !important;height:auto !important;}

        /* Una franja de color al costado según en qué está la tarea. */
        .fila-tarea.estado-por_hacer .col-num{box-shadow:inset 4px 0 0 #9ca3af;}
        .fila-tarea.estado-en_curso .col-num{box-shadow:inset 4px 0 0 var(--yellow);}
        /* La orden de compra ya emitida: amarillo oscuro, para diferenciarla del
           amarillo vivo de lo que se está cotizando. */
        .fila-tarea.estado-orden_compra .col-num{box-shadow:inset 4px 0 0 #8a6500;}
        .fila-tarea.estado-listo .col-num{box-shadow:inset 4px 0 0 var(--green);}
        .fila-tarea.estado-cancelado .col-num{box-shadow:inset 4px 0 0 #6b7280;}
        .fila-tarea.estado-listo .col-tarea b{color:#6b7280;text-decoration:line-through;}
        .fila-tarea.estado-cancelado .col-tarea b{color:#6b7280;text-decoration:line-through;}

        /* El estado se cambia acá mismo: al elegir, se guarda y el reloj arranca o se para. */
        .select-estado-tarea{
            width:100%;height:24px;border:1px solid #d8dde3;border-radius:7px;background:#fff;
            font-family:inherit;font-size:10.5px;font-weight:900;color:#111;cursor:pointer;padding:0 4px;outline:none;
        }
        .select-estado-tarea:focus{border-color:var(--yellow);box-shadow:0 0 0 3px rgba(255,193,7,.14);}
        .fila-tarea.estado-en_curso .select-estado-tarea{background:#fff8e1;border-color:#ffe08a;}
        .fila-tarea.estado-orden_compra .select-estado-tarea{background:#fffdf3;border-color:#c8a200;color:#6b5200;}
        .fila-tarea.estado-listo .select-estado-tarea{background:#ecfdf5;border-color:#a7f3d0;}
        .fila-tarea.estado-cancelado .select-estado-tarea{background:#f3f4f6;border-color:#cbd5e1;color:#4b5563;}

        /* Estado y Tiempo van centrados en su columna, con el rótulo de arriba
           centrado igual, para que no queden pegados al borde de la izquierda. */
        .col-estado{padding-left:6px !important;padding-right:6px !important;}
        .col-tiempo{text-align:center;padding-left:4px !important;padding-right:4px !important;}
        .tabla-tablero thead th.th-estado,.tabla-tablero thead th.th-tiempo{text-align:center;}
        .col-borrar{text-align:center;padding:0 !important;}
        .col-borrar form{display:inline;}
        .btn-borrar-tarea{
            width:24px;height:24px;border:1px solid #fecaca;border-radius:7px;background:#fee2e2;color:#b91c1c;
            cursor:pointer;display:inline-flex;align-items:center;justify-content:center;font-size:10px;
        }
        .btn-borrar-tarea:hover{background:#dc3545;border-color:#dc3545;color:#fff;}
        .aviso-borra{margin-left:6px;font-size:9.5px;font-weight:800;color:#a0a7b0;}

        /* El papelito avisa que la tarea tiene descripción: se lee pasando el mouse. */
        .task-tiene-desc{margin-left:5px;font-size:10px;color:#c8a200;}
        .fila-tarea:hover .task-tiene-desc{color:#a37f00;}

        /* El reloj de la tarea. Amarillo mientras corre. */
        .task-tiempo{display:inline-flex;align-items:center;gap:5px;padding:1px 7px;border-radius:999px;background:#f1f5f9;color:#475569;font-size:9.5px;font-weight:900;white-space:nowrap;cursor:help;}
        .task-tiempo i{font-size:9px;}
        .task-tiempo.corriendo{background:#fff8e1;color:#8a6500;box-shadow:inset 0 0 0 1px var(--yellow);}
        .task-tiempo.corriendo i{animation:latidoReloj 1.6s ease-in-out infinite;}
        @keyframes latidoReloj{0%,100%{opacity:1;}50%{opacity:.35;}}
    <?php
}

/*
   El JavaScript del tablero: el reloj en vivo, el cambio de estado, el globito
   de la descripción y la puesta al día cada medio minuto. Va dentro del
   <script> de la página. $pagina es a quién le pregunta y a quién le guarda.
*/
function tableroScript(string $pagina): void
{
    ?>
const TABLERO_PAGINA = <?= json_encode($pagina) ?>;
/* =========================================================
   LA GRILLA DE TAREAS
   Reemplaza al tablero de tarjetas que se arrastraban. El estado se cambia en la
   celda "Estado" de cada fila; eso guarda y, de paso, arranca o pausa el reloj.
   ========================================================= */

/* El tiempo en palabras cortas, igual que lo escribe el servidor:
   9s · 1m 05s · 27h 46m 09s. Los segundos van siempre, si no el reloj de las
   tareas largas parece detenido. */
/* Los estados en que el reloj corre: mientras se cotiza y mientras se espera la
   orden de compra. Tiene que decir lo mismo que estadosConRelojCorriendo() del
   servidor. */
const ESTADOS_CORRIENDO = ['en_curso', 'orden_compra'];

function tiempoEnPalabras(segundos){
    const s = Math.max(0, parseInt(segundos, 10) || 0);
    if (s < 60) return s + 's';

    const dosCifras = n => String(n).padStart(2, '0');

    const m = Math.floor(s / 60);
    if (m < 60) return m + 'm ' + dosCifras(s % 60) + 's';

    const h = Math.floor(m / 60);
    return h + 'h ' + dosCifras(m % 60) + 'm ' + dosCifras(s % 60) + 's';
}

/* Escribe el reloj de una fila: los segundos que lleva y si va corriendo. */
function pintarRelojFila(fila, segundos, corriendo){
    if (!fila) return;
    const celda = fila.querySelector('.col-tiempo');
    if (!celda) return;

    const segs = Math.max(0, parseInt(segundos, 10) || 0);
    if (segs === 0 && !corriendo) {
        celda.innerHTML = '<span class="vacio">—</span>';
        return;
    }

    let chip = celda.querySelector('.task-tiempo');
    if (!chip) {
        celda.innerHTML = '<span class="task-tiempo"><i class="fas fa-clock"></i> <b></b></span>';
        chip = celda.querySelector('.task-tiempo');
    }

    chip.dataset.segundos = segs;
    chip.dataset.corriendo = corriendo ? '1' : '0';
    /* Desde qué momento del reloj del navegador se cuenta: así el segundero avanza
       parejo sin depender de que el intervalo caiga justo. */
    chip.dataset.desde = Date.now();
    chip.classList.toggle('corriendo', !!corriendo);
    chip.title = corriendo
        ? 'Corriendo: se detiene al sacarla de En curso'
        : 'Tiempo dedicado. Sigue contando al volver a En curso';

    const icono = chip.querySelector('i');
    if (icono) icono.className = 'fas fa-' + (corriendo ? 'stopwatch' : 'clock');
    const texto = chip.querySelector('b');
    if (texto) texto.textContent = tiempoEnPalabras(segs);
}

/* Deja la fila con los colores del estado que le corresponde. */
function marcarEstadoEnFila(fila, estado){
    if (!fila) return;
    fila.classList.remove('estado-por_hacer', 'estado-en_curso', 'estado-orden_compra', 'estado-listo', 'estado-cancelado');
    fila.classList.add('estado-' + estado);
    fila.dataset.currentEstado = estado;

    const sel = fila.querySelector('.select-estado-tarea');
    if (sel && sel.value !== estado) sel.value = estado;

    /* Si la página dibuja su propio selector de estado (Gestión de compras lo hace,
       para no mostrar el azul del navegador), acá se le avisa para que se ponga al
       día. En la portada esta función no existe y no pasa nada. */
    if (typeof tableroAlPintarEstado === 'function') tableroAlPintarEstado(fila, estado);

    /* El aviso de "se borra en X horas" solo va en las terminadas. */
    const aviso = fila.querySelector('.aviso-borra');
    if (estado !== 'listo' && aviso) aviso.remove();
}

/*
   Se cambió el estado en la celda: se guarda y el reloj arranca o se pausa. El
   reloj se pinta al tiro, sin esperar la respuesta, y después llega el número
   exacto de la base.
*/
async function cambiarEstadoTareaDesdeGrilla(select){
    const fila = select.closest('.fila-tarea');
    if (!fila) return;

    const id = fila.dataset.taskId;
    const estado = select.value;
    const estadoAnterior = fila.dataset.currentEstado || '';
    if (estado === estadoAnterior) return;

    const chip = fila.querySelector('.task-tiempo');
    const segundosAntes = chip ? (parseInt(chip.dataset.segundos, 10) || 0) : 0;
    const corriaAntes = chip ? chip.dataset.corriendo === '1' : false;

    marcarEstadoEnFila(fila, estado);
    pintarRelojFila(fila, segundosAntes, ESTADOS_CORRIENDO.includes(estado));
    fila.dataset.guardando = '1';

    const fd = new FormData();
    fd.append('task_action', 'move_ajax');
    fd.append('id_tarea', id);
    fd.append('estado_tarea', estado);

    try {
        const resp = await fetch(TABLERO_PAGINA, {method:'POST', body:fd, cache:'no-store'});
        if (!resp.ok) throw new Error('El servidor respondió ' + resp.status);
        const out = await resp.json();
        if (!out.ok) throw new Error(out.error || 'No se pudo cambiar el estado.');
        pintarRelojFila(fila, out.segundos, out.corriendo);

        /* Si la página quiere hacer algo más al cambiar de estado, lo hace acá. En
           Gestión de compras esto es lo que pasa la compra a la grilla cuando se
           marca Comprada. En la portada no existe y no pasa nada. */
        if (typeof tableroAlCambiarEstado === "function") {
            tableroAlCambiarEstado(fila, estado);
        }
    } catch(err) {
        /* No quedó guardado: la fila vuelve a como estaba. */
        marcarEstadoEnFila(fila, estadoAnterior);
        pintarRelojFila(fila, segundosAntes, corriaAntes);
        alert('No se pudo guardar el cambio de esta tarea, así que volvió a su estado anterior.\n\n' +
              'Motivo: ' + (err && err.message ? err.message : 'sin respuesta del servidor') +
              '\n\nSi estabas mucho rato con la página abierta, recárgala y vuelve a intentar.');
    } finally {
        delete fila.dataset.guardando;
    }
}

/*
   EL CUADRITO DE LA DESCRIPCIÓN
   Se pasa el mouse por cualquier parte de la fila y aparece la descripción en un
   cuadrito chico que sigue al cursor. Va pegado al body para que no lo corte el
   scroll del listado.
*/
let popDesc = null;

function cajaPopDescripcion(){
    if (popDesc) return popDesc;
    popDesc = document.createElement('div');
    popDesc.className = 'pop-desc';
    popDesc.innerHTML = '<span class="pop-desc-titulo">Descripción</span><span class="pop-desc-texto"></span>';
    document.body.appendChild(popDesc);
    return popDesc;
}

function ubicarPopDescripcion(e){
    const caja = cajaPopDescripcion();
    const ancho = caja.offsetWidth || 280;
    const alto = caja.offsetHeight || 60;
    let x = e.clientX + 14;
    let y = e.clientY + 16;
    if (x + ancho > window.innerWidth - 10) x = e.clientX - ancho - 14;
    if (y + alto > window.innerHeight - 10) y = e.clientY - alto - 14;
    caja.style.left = Math.max(8, x) + 'px';
    caja.style.top = Math.max(8, y) + 'px';
}

function mostrarPopDescripcion(e, texto){
    const caja = cajaPopDescripcion();
    caja.querySelector('.pop-desc-texto').textContent = texto;
    caja.classList.add('visible');
    ubicarPopDescripcion(e);
}

function ocultarPopDescripcion(){
    if (popDesc) popDesc.classList.remove('visible');
}

function activarPopDescripciones(){
    document.querySelectorAll('.fila-tarea[data-descripcion]').forEach(fila => {
        if (fila.dataset.popListo === '1') return;
        fila.dataset.popListo = '1';
        fila.addEventListener('mouseenter', e => mostrarPopDescripcion(e, fila.dataset.descripcion || ''));
        fila.addEventListener('mousemove', ubicarPopDescripcion);
        fila.addEventListener('mouseleave', ocultarPopDescripcion);
    });
}

/* El segundero: cada segundo se vuelve a escribir el tiempo de las que están en
   curso, sin recargar ni preguntarle nada al servidor. */
function avanzarRelojesDeTareas(){
    const ahora = Date.now();
    document.querySelectorAll('.task-tiempo[data-corriendo="1"]').forEach(chip => {
        const fila = chip.closest('.fila-tarea');
        if (fila && !ESTADOS_CORRIENDO.includes(fila.dataset.currentEstado)) {
            chip.dataset.corriendo = '0';
            chip.classList.remove('corriendo');
            const icono = chip.querySelector('i');
            if (icono) icono.className = 'fas fa-clock';
            return;
        }
        const base = parseInt(chip.dataset.segundos, 10) || 0;
        const desde = parseInt(chip.dataset.desde, 10) || ahora;
        const texto = chip.querySelector('b');
        if (texto) texto.textContent = tiempoEnPalabras(base + Math.max(0, Math.floor((ahora - desde) / 1000)));
    });
}
setInterval(avanzarRelojesDeTareas, 1000);

/*
   PONER LA PANTALLA AL DÍA SOLA
   Cada medio minuto se le pregunta al servidor cómo va cada tarea: así el reloj no
   se queda con un estado viejo y, si la otra persona cambia algo desde su
   computador, acá se ve solo.
*/
async function sincronizarTareasDesdeElServidor(){
    let datos;
    try {
        const resp = await fetch(TABLERO_PAGINA + '?action=tiempos_tareas', {cache: 'no-store'});
        datos = await resp.json();
    } catch (e) {
        return;
    }
    if (!datos || !datos.ok || !Array.isArray(datos.tareas)) return;

    datos.tareas.forEach(t => {
        const fila = document.querySelector('.fila-tarea[data-task-id="' + t.id + '"]');
        if (!fila || fila.dataset.guardando === '1') return;
        if (fila.dataset.currentEstado !== t.estado) marcarEstadoEnFila(fila, t.estado);
        pintarRelojFila(fila, t.segundos, t.corriendo);
    });

    /* Las que ya no están en el servidor (borradas o vencidas) se sacan. */
    const ids = datos.tareas.map(t => String(t.id));
    document.querySelectorAll('.fila-tarea').forEach(fila => {
        if (fila.dataset.guardando === '1') return;
        if (!ids.includes(String(fila.dataset.taskId))) fila.remove();
    });
}
setInterval(sincronizarTareasDesdeElServidor, 30000);

/* El botón Agregar aparece recién cuando hay algo escrito. Sirve para cualquier
   tablero: busca el botón dentro del mismo formulario, así no depende del nombre
   del campo. */
function mostrarBotonAgregar(campo){
    if (!campo || !campo.form) return;
    const boton = campo.form.querySelector('button[type="submit"]');
    if (!boton) return;
    boton.hidden = campo.value.trim() === '';
}
document.querySelectorAll('.task-add-form .campo-titulo').forEach(mostrarBotonAgregar);

activarPopDescripciones();

/* Los relojes que vienen corriendo desde el servidor empiezan a contar acá. */
document.querySelectorAll('.task-tiempo[data-corriendo="1"]').forEach(chip => {
    chip.dataset.desde = Date.now();
});
avanzarRelojesDeTareas();
    <?php
}
