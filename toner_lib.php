<?php
/* =========================================================================
   LA LECTURA DIARIA DEL TÓNER

   Acá vive todo lo que hace falta para preguntarle a cada impresora cómo va su
   tóner y guardar la lectura del día en toner_historial_diario. Lo usan dos
   lugares:

     · index.php          el botón "Actualizar hoy" del panel Tóner bajo, que
                          va impresora por impresora mostrando el avance.
     · toner_diario.php   la tarea que corre sola una vez al día, sin que nadie
                          tenga que apretar el botón.

   Antes esto estaba escrito solo dentro de index.php y por eso había que
   abrir la página y apretar el botón a mano.

   CÓMO SE LEE UNA IMPRESORA
   Se le pide su página web por HTTP (son Ricoh, tienen una página de estado) y
   del HTML se saca el porcentaje de tóner y el contador. Antes de creerle, se
   revisa que el HH que aparece en esa página sea el que tenemos anotado: así,
   si a una impresora le cambiaron la IP, no se guarda la lectura de otra.

   Una impresora apagada o que no contesta queda como "Offline" y no borra lo
   que ya había: eso lo cuida guardarTonerDelDia().
   ========================================================================= */

/* Si dos archivos lo piden, se carga una sola vez. */
if (defined('TONER_LIB_CARGADO')) { return; }
define('TONER_LIB_CARGADO', true);

function tonerNumeroIndex($estado) {
    $estado = trim((string)$estado);
    if ($estado === '') return null;
    if (preg_match('/(\d{1,3})/', $estado, $m)) {
        $n = (int)$m[1];
        if ($n < 0) $n = 0;
        if ($n > 100) $n = 100;
        return $n;
    }
    return null;
}

// =========================================================
// LECTURA DIRECTA DE TÓNER/CONTADOR DESDE INDEX
// No usa toner_cache.json ni impresoras.php. Se llama uno por uno desde JS.
// =========================================================
function normalizarHHIndexDirecto($valor) {
    return preg_replace('/\D+/', '', (string)$valor);
}

function validarIpHHIndexDirecto($ip, $expected_hh) {
    $expected = normalizarHHIndexDirecto($expected_hh);
    if ($ip === '' || $expected === '') return true; // si no hay HH, no bloquea lectura

    $rutas = [
        "/web/guest/es/websys/webArch/topPage.cgi",
        "/web/guest/en/websys/webArch/topPage.cgi",
        "/web/guest/es/websys/webArch/mainFrame.cgi",
        "/web/guest/en/websys/webArch/mainFrame.cgi",
        "/"
    ];

    foreach ($rutas as $ruta) {
        $ch = curl_init("http://" . $ip . $ruta);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36");
        $html = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code == 200 && $html) {
            if (strpos(normalizarHHIndexDirecto($html), $expected) !== false) return true;
        }
    }
    return false;
}

function leerTonerContadorDirectoIndex($ip, $expected_hh = '') {
    $ip = trim((string)$ip);
    $expected_hh = trim((string)$expected_hh);

    if ($ip === '') {
        return ['ok' => false, 'estado' => 'Sin IP', 'contador' => 'N/A', 'sistema' => 'N/A'];
    }

    if ($expected_hh !== '' && !validarIpHHIndexDirecto($ip, $expected_hh)) {
        return ['ok' => true, 'estado' => 'Offline', 'contador' => 'N/A', 'sistema' => 'N/A', 'validacion' => 'IP_NO_CORRESPONDE_HH'];
    }

    $rutas = [
        "/web/guest/es/websys/webArch/getStatus.cgi",
        "/web/guest/en/websys/webArch/getStatus.cgi",
        "/web/guest/es/websys/status/getUnificationCounter.cgi",
        "/web/guest/en/websys/status/getUnificationCounter.cgi",
        "/web/guest/es/websys/webArch/topPage.cgi",
        "/web/guest/en/websys/webArch/topPage.cgi",
        "/"
    ];

    $estado = 'Offline';
    $contador = 'N/A';
    $sistema = 'Desconocido';
    $toner_ok = false;
    $contador_ok = false;
    $sistema_ok = false;

    foreach ($rutas as $ruta) {
        $ch = curl_init("http://" . $ip . $ruta);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36");
        $html = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code == 200 && $html) {
            if ($estado === 'Offline') $estado = 'Error Lectura';

            if (!$toner_ok) {
                $directo = false;
                $encontrado = preg_match('/class="tonerArea"[^>]*>\s*<img[^>]+width="(\d+)"/is', $html, $m);
                if (!$encontrado) $encontrado = preg_match('/deviceStTnB[a-zA-Z0-9_.]*?width="(\d+)"/is', $html, $m);
                if (!$encontrado) {
                    $encontrado = preg_match('/alt="\s*(\d{1,3})\s*%"/is', $html, $m);
                    if ($encontrado) $directo = true;
                }
                if (!$encontrado) {
                    $texto_tmp = preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($html)));
                    $encontrado = preg_match('/(?:T[oó]ner|Toner)[^0-9]{0,40}(\d{1,3})\s*%/i', $texto_tmp, $m);
                    if ($encontrado) $directo = true;
                }
                if ($encontrado) {
                    $valor = intval($m[1]);
                    $porcentaje = $directo ? $valor : round(($valor / 160) * 100);
                    if ($porcentaje > 100) $porcentaje = 100;
                    if ($porcentaje < 0) $porcentaje = 0;
                    $estado = $porcentaje . '%';
                    $toner_ok = true;
                }
            }

            $texto = preg_replace('/\s+/', ' ', strip_tags(html_entity_decode($html)));

            if (!$contador_ok) {
                if (preg_match('/(?:Contador total|Total counter|Total)\s*:?\s*(\d+)/i', $texto, $m)) {
                    $contador = $m[1];
                    $contador_ok = true;
                } elseif (preg_match('/(?:B\/?N|Black\s*&\s*White|Blanco\s*y\s*negro)[^0-9]{0,80}(\d{3,})/i', $texto, $m)) {
                    $contador = $m[1];
                    $contador_ok = true;
                }
            }

            if (!$sistema_ok) {
                if (preg_match('/(?:Sistema|System)\s+(.{1,50}?)\s+(?:T[oó]ner|Toner)/i', $texto, $m)) {
                    $sys = trim(ltrim(trim($m[1]), ':> -'));
                    if ($sys !== '') {
                        $sistema = $sys;
                        $sistema_ok = true;
                    }
                }
            }

            if ($toner_ok && $contador_ok && $sistema_ok) break;
        }
    }

    return ['ok' => true, 'estado' => $estado, 'contador' => $contador, 'sistema' => $sistema];
}

/*
   LAS IMPRESORAS A LAS QUE SE LES PREGUNTA
   Todas las que tienen IP anotada. Es la misma lista que usa el botón del panel.
*/
function impresorasParaTonerDiario(PDO $pdo): array
{
    try {
        $stmt = $pdo->query("
            SELECT hh, ip, sucursal, ubicacion_fisica, tipo_uso, ultimo_contador
            FROM impresoras
            WHERE ip IS NOT NULL AND TRIM(ip) <> ''
            ORDER BY sucursal ASC, ubicacion_fisica ASC, hh ASC
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/*
   LA TABLA DONDE SE GUARDA LA LECTURA DEL DÍA
   Una fila por impresora y por día: la clave (fecha, hh) impide duplicados, así
   que guardar dos veces el mismo día no repite, actualiza.
*/
function asegurarTablaTonerDiario(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS toner_historial_diario (
            id INT AUTO_INCREMENT PRIMARY KEY,
            fecha DATE NOT NULL,
            hh VARCHAR(50) NOT NULL,
            ip VARCHAR(50) DEFAULT NULL,
            sucursal VARCHAR(150) DEFAULT NULL,
            ubicacion_fisica VARCHAR(200) DEFAULT NULL,
            tipo_uso VARCHAR(80) DEFAULT NULL,
            toner_porcentaje INT DEFAULT NULL,
            contador_tiempo_real INT DEFAULT NULL,
            estado VARCHAR(120) DEFAULT NULL,
            origen VARCHAR(50) DEFAULT 'index_directo',
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            actualizado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_fecha_hh (fecha, hh),
            KEY idx_fecha (fecha),
            KEY idx_hh (hh)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* La tabla ya existía sin estas columnas: se agregan sin perder lo que hay. */
    try { $pdo->exec("ALTER TABLE toner_historial_diario ADD COLUMN contador_tiempo_real INT DEFAULT NULL AFTER toner_porcentaje"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE toner_historial_diario ADD COLUMN origen VARCHAR(50) DEFAULT 'index_directo' AFTER estado"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE toner_historial_diario ADD COLUMN actualizado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER creado_en"); } catch (Throwable $e) {}
}

/*
   GUARDA LAS LECTURAS DEL DÍA

   $items es una lista de ['ip' => ..., 'hh' => ..., 'estado' => ..., 'contador' => ...],
   tal como las devuelve leerTonerContadorDirectoIndex().

   $origen queda anotado en cada fila para saber después si la lectura la hizo
   una persona con el botón ('index_directo') o la tarea de la noche ('tarea_diaria').

   EL CUIDADO IMPORTANTE: el día se borra y se vuelve a escribir, pero SOLO si
   esta corrida trajo al menos una lectura de tóner de verdad. Si la red estaba
   caída y todas contestaron "Offline", no se borra nada: es mejor quedarse con
   la lectura de ayer que dejar el panel en blanco.
*/
function guardarTonerDelDia(PDO $pdo, array $items, string $origen = 'index_directo'): array
{
    asegurarTablaTonerDiario($pdo);

    $stmtImp = $pdo->prepare("
        SELECT hh, ip, sucursal, ubicacion_fisica, tipo_uso, ultimo_contador
        FROM impresoras
        WHERE (TRIM(hh) = TRIM(?) AND TRIM(?) <> '') OR TRIM(ip) = TRIM(?)
        ORDER BY CASE WHEN TRIM(hh) = TRIM(?) THEN 0 ELSE 1 END
        LIMIT 1
    ");
    $stmtSave = $pdo->prepare("
        INSERT INTO toner_historial_diario
            (fecha, hh, ip, sucursal, ubicacion_fisica, tipo_uso, toner_porcentaje, contador_tiempo_real, estado, origen)
        VALUES
            (CURDATE(), ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            ip = VALUES(ip),
            sucursal = VALUES(sucursal),
            ubicacion_fisica = VALUES(ubicacion_fisica),
            tipo_uso = VALUES(tipo_uso),
            toner_porcentaje = VALUES(toner_porcentaje),
            contador_tiempo_real = VALUES(contador_tiempo_real),
            estado = VALUES(estado),
            origen = VALUES(origen),
            actualizado_en = CURRENT_TIMESTAMP
    ");

    /* Cuántas trajeron un porcentaje de verdad. */
    $conPorcentaje = 0;
    foreach ($items as $it) {
        if (tonerNumeroIndex((string)($it['estado'] ?? '')) !== null) $conPorcentaje++;
    }

    /* Si no se pudo leer ninguna, no se toca el día: se deja lo que había. */
    if ($conPorcentaje === 0) {
        return ['guardados' => 0, 'lecturas_toner' => 0, 'ignorados' => count($items), 'dia_borrado' => false];
    }

    $pdo->prepare("DELETE FROM toner_historial_diario WHERE fecha = CURDATE()")->execute();

    $guardados = 0;
    $ignorados = 0;
    $lecturas_toner = 0;

    foreach ($items as $it) {
        $ip = trim((string)($it['ip'] ?? ''));
        $hhItem = trim((string)($it['hh'] ?? ''));
        $estado = trim((string)($it['estado'] ?? ''));
        $contadorTiempoReal = isset($it['contador']) ? intval(preg_replace('/[^0-9]/', '', (string)$it['contador'])) : null;
        if ($contadorTiempoReal !== null && $contadorTiempoReal <= 0) $contadorTiempoReal = null;
        if ($ip === '' || $estado === '') { $ignorados++; continue; }

        $pct = tonerNumeroIndex($estado);
        if ($pct !== null) $lecturas_toner++;

        $stmtImp->execute([$hhItem, $hhItem, $ip, $hhItem]);
        $imp = $stmtImp->fetch(PDO::FETCH_ASSOC);
        if (!$imp || trim((string)($imp['hh'] ?? '')) === '') { $ignorados++; continue; }

        /* Si no se pudo leer el contador en vivo, se guarda el último que hay en
           la base. Así el modal "Pedir tóner" siempre muestra un número. */
        if ($contadorTiempoReal === null) {
            $ultimoBd = intval($imp['ultimo_contador'] ?? 0);
            if ($ultimoBd > 0) $contadorTiempoReal = $ultimoBd;
        }

        $stmtSave->execute([
            trim((string)$imp['hh']),
            trim((string)($imp['ip'] ?? $ip)),
            trim((string)($imp['sucursal'] ?? '')),
            trim((string)($imp['ubicacion_fisica'] ?? '')),
            trim((string)($imp['tipo_uso'] ?? '')),
            $pct,
            $contadorTiempoReal,
            $estado,
            $origen
        ]);

        if ($contadorTiempoReal !== null) {
            try {
                $pdo->prepare("UPDATE impresoras SET ultimo_contador = ? WHERE TRIM(hh) = TRIM(?)")
                    ->execute([$contadorTiempoReal, trim((string)$imp['hh'])]);
            } catch (Throwable $e) {}
        }

        $guardados++;
    }

    return ['guardados' => $guardados, 'lecturas_toner' => $lecturas_toner, 'ignorados' => $ignorados, 'dia_borrado' => true];
}

/*
   ¿YA SE LEYÓ EL TÓNER HOY?
   Devuelve cuántas lecturas con porcentaje hay guardadas hoy. La tarea diaria lo
   usa para no repetir el trabajo si alguien ya apretó el botón.
*/
function lecturasTonerDeHoy(PDO $pdo): int
{
    try {
        asegurarTablaTonerDiario($pdo);
        return (int)$pdo->query("
            SELECT COUNT(*) FROM toner_historial_diario
            WHERE fecha = CURDATE() AND toner_porcentaje IS NOT NULL
        ")->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/*
   LA CORRIDA COMPLETA: PREGUNTA A TODAS Y GUARDA

   $avisar es una función opcional para contar el avance por pantalla; la tarea
   diaria la usa para escribir el registro. Recibe (cuántas van, cuántas son, la
   impresora, lo que contestó).

   Devuelve el resumen para poder escribirlo en el registro.
*/
function correrTonerDelDia(PDO $pdo, ?callable $avisar = null, string $origen = 'tarea_diaria'): array
{
    $impresoras = impresorasParaTonerDiario($pdo);
    $total = count($impresoras);
    $items = [];
    $contestaron = 0;

    foreach ($impresoras as $i => $imp) {
        $ip = trim((string)($imp['ip'] ?? ''));
        $hh = trim((string)($imp['hh'] ?? ''));
        if ($ip === '') continue;

        $lectura = leerTonerContadorDirectoIndex($ip, $hh);
        $estado = trim((string)($lectura['estado'] ?? ''));
        if (tonerNumeroIndex($estado) !== null) $contestaron++;

        $items[] = [
            'ip' => $ip,
            'hh' => $hh,
            'estado' => $estado,
            'contador' => $lectura['contador'] ?? '',
        ];

        if ($avisar) $avisar($i + 1, $total, $imp, $lectura);
    }

    $guardado = guardarTonerDelDia($pdo, $items, $origen);
    return array_merge($guardado, ['total_impresoras' => $total, 'contestaron' => $contestaron]);
}