<?php
/* =========================================================
   PAPELERA COMPARTIDA
   Lo que se borra desde los maestros no se pierde: se guarda acá
   con todos sus datos y se puede recuperar. Pasados 30 días sin
   recuperarlo, se elimina de verdad.
   ========================================================= */

const PAPELERA_DIAS = 30;

function asegurarPapelera(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS papelera (
            id INT AUTO_INCREMENT PRIMARY KEY,
            modulo VARCHAR(40) NOT NULL,
            tabla VARCHAR(64) NOT NULL,
            registro_id INT NOT NULL,
            etiqueta VARCHAR(200) DEFAULT NULL,
            sucursal VARCHAR(150) DEFAULT NULL,
            datos MEDIUMTEXT NOT NULL,
            borrado_por VARCHAR(120) DEFAULT NULL,
            borrado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_modulo (modulo),
            KEY idx_borrado_en (borrado_en)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/* Quién está borrando, para dejarlo anotado. */
function quienBorraPapelera(): string {
    foreach (['nombre', 'nombre_usuario', 'usuario_codigo', 'codigo', 'usuario'] as $clave) {
        $valor = trim((string)($_SESSION[$clave] ?? ''));
        if ($valor !== '') return mb_substr($valor, 0, 120, 'UTF-8');
    }
    return 'Sistema';
}

/* Manda un registro a la papelera y lo saca de su tabla. Devuelve true si
   alcanzó a guardarlo; si algo falla no borra nada.

   $hijos son las filas de detalle que no sirven sin su registro padre, por
   ejemplo las líneas del desglose Starlink:
       [['tabla' => 'starlink_lineas', 'columna' => 'cuenta_id']]
   Se guardan junto al padre y vuelven con él al recuperarlo. */
function enviarAPapelera(PDO $pdo, string $modulo, string $tabla, int $registroId, string $etiqueta = '', string $sucursal = '', array $hijos = []): bool {
    if ($registroId <= 0) return false;
    asegurarPapelera($pdo);

    $tablaSegura = preg_replace('/[^a-zA-Z0-9_]/', '', $tabla);
    if ($tablaSegura === '') return false;

    $st = $pdo->prepare("SELECT * FROM `$tablaSegura` WHERE id = ? LIMIT 1");
    $st->execute([$registroId]);
    $fila = $st->fetch(PDO::FETCH_ASSOC);
    if (!$fila) return false;

    /* El detalle se guarda dentro del mismo paquete, bajo una clave aparte. */
    $paquete = $fila;
    $guardados = [];
    foreach ($hijos as $hijo) {
        $tablaHijo = preg_replace('/[^a-zA-Z0-9_]/', '', (string)($hijo['tabla'] ?? ''));
        $columna   = preg_replace('/[^a-zA-Z0-9_]/', '', (string)($hijo['columna'] ?? ''));
        if ($tablaHijo === '' || $columna === '') continue;
        try {
            $sh = $pdo->prepare("SELECT * FROM `$tablaHijo` WHERE `$columna` = ?");
            $sh->execute([$registroId]);
            $guardados[] = ['tabla' => $tablaHijo, 'columna' => $columna, 'filas' => $sh->fetchAll(PDO::FETCH_ASSOC)];
        } catch (Throwable $e) {
            return false;   // si no se puede respaldar el detalle, no se borra nada
        }
    }
    if ($guardados) $paquete['__hijos'] = $guardados;

    $pdo->prepare("
        INSERT INTO papelera (modulo, tabla, registro_id, etiqueta, sucursal, datos, borrado_por)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ")->execute([
        mb_substr($modulo, 0, 40, 'UTF-8'),
        $tablaSegura,
        $registroId,
        mb_substr($etiqueta, 0, 200, 'UTF-8'),
        mb_substr($sucursal, 0, 150, 'UTF-8'),
        json_encode($paquete, JSON_UNESCAPED_UNICODE),
        quienBorraPapelera(),
    ]);

    foreach ($guardados as $g) {
        $pdo->prepare("DELETE FROM `{$g['tabla']}` WHERE `{$g['columna']}` = ?")->execute([$registroId]);
    }
    $pdo->prepare("DELETE FROM `$tablaSegura` WHERE id = ?")->execute([$registroId]);
    return true;
}

/* Devuelve el registro a su tabla. Si su id quedó ocupado, entra con uno nuevo. */
function restaurarDePapelera(PDO $pdo, int $papeleraId): array {
    asegurarPapelera($pdo);
    $st = $pdo->prepare("SELECT * FROM papelera WHERE id = ? LIMIT 1");
    $st->execute([$papeleraId]);
    $item = $st->fetch(PDO::FETCH_ASSOC);
    if (!$item) return ['ok' => false, 'mensaje' => 'Ese elemento ya no está en la papelera.'];

    $tabla = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$item['tabla']);
    $datos = json_decode((string)$item['datos'], true);
    if ($tabla === '' || !is_array($datos)) return ['ok' => false, 'mensaje' => 'No se pudo leer lo guardado.'];

    /* Solo se reponen las columnas que la tabla todavía tiene. */
    $columnas = [];
    foreach ($pdo->query("SHOW COLUMNS FROM `$tabla`") as $col) $columnas[$col['Field']] = true;
    $fila = array_intersect_key($datos, $columnas);
    if (!$fila) return ['ok' => false, 'mensaje' => 'La tabla cambió y no calza ninguna columna.'];

    /* Si el id original está libre se conserva, para no romper lo que apunte a él. */
    $idOriginal = (int)($fila['id'] ?? 0);
    if ($idOriginal > 0) {
        $ocupado = $pdo->prepare("SELECT COUNT(*) FROM `$tabla` WHERE id = ?");
        $ocupado->execute([$idOriginal]);
        if ((int)$ocupado->fetchColumn() > 0) unset($fila['id']);
    } else {
        unset($fila['id']);
    }

    $cols = array_keys($fila);
    $marcas = implode(', ', array_fill(0, count($cols), '?'));
    $sql = "INSERT INTO `$tabla` (`" . implode('`, `', $cols) . "`) VALUES ($marcas)";
    try {
        $pdo->prepare($sql)->execute(array_values($fila));
        $idFinal = isset($fila['id']) ? (int)$fila['id'] : (int)$pdo->lastInsertId();
    } catch (Throwable $e) {
        return ['ok' => false, 'mensaje' => 'No se pudo reponer: ' . $e->getMessage()];
    }

    /* Vuelve el detalle, apuntando al id con el que quedó el padre. */
    $detalle = 0;
    foreach ((is_array($datos['__hijos'] ?? null) ? $datos['__hijos'] : []) as $hijo) {
        $tablaHijo = preg_replace('/[^a-zA-Z0-9_]/', '', (string)($hijo['tabla'] ?? ''));
        $columna   = preg_replace('/[^a-zA-Z0-9_]/', '', (string)($hijo['columna'] ?? ''));
        if ($tablaHijo === '' || $columna === '' || !is_array($hijo['filas'] ?? null)) continue;
        try {
            $colsHijo = [];
            foreach ($pdo->query("SHOW COLUMNS FROM `$tablaHijo`") as $col) $colsHijo[$col['Field']] = true;
            foreach ($hijo['filas'] as $filaHijo) {
                if (!is_array($filaHijo)) continue;
                $limpia = array_intersect_key($filaHijo, $colsHijo);
                unset($limpia['id']);                 // el detalle entra con id nuevo
                if (!$limpia) continue;
                $limpia[$columna] = $idFinal;
                $ch = array_keys($limpia);
                $pdo->prepare("INSERT INTO `$tablaHijo` (`" . implode('`, `', $ch) . "`) VALUES (" . implode(', ', array_fill(0, count($ch), '?')) . ")")
                    ->execute(array_values($limpia));
                $detalle++;
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'mensaje' => 'Se repuso el registro, pero no su detalle: ' . $e->getMessage()];
        }
    }

    $pdo->prepare("DELETE FROM papelera WHERE id = ?")->execute([$papeleraId]);
    return [
        'ok' => true,
        'mensaje' => 'Recuperado: ' . ($item['etiqueta'] ?: 'registro') . '.'
            . ($detalle > 0 ? ' Con ' . $detalle . ' línea(s) de detalle.' : ''),
    ];
}

/* Borra de verdad lo que lleve más de 30 días en la papelera. */
function purgarPapelera(PDO $pdo, int $dias = PAPELERA_DIAS): int {
    asegurarPapelera($pdo);
    $st = $pdo->prepare("DELETE FROM papelera WHERE borrado_en < (NOW() - INTERVAL ? DAY)");
    $st->execute([$dias]);
    return $st->rowCount();
}

/* Cuántos días le quedan a un elemento antes de eliminarse solo. */
function diasRestantesPapelera(string $borradoEn, int $dias = PAPELERA_DIAS): int {
    $ts = strtotime($borradoEn);
    if (!$ts) return $dias;
    $restan = (int)ceil(($ts + $dias * 86400 - time()) / 86400);
    return max(0, $restan);
}
