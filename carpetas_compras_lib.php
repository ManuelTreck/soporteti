<?php
/*
   LAS CARPETAS DE COMPRAS

   El respaldo de cada compra vive en el computador, en COMPRAS FINALIZADAS:
   una carpeta por compra, con las cotizaciones, la OC, la factura y lo que
   haya (guías, rendiciones, escaneos, planillas). Esto guarda esas carpetas tal
   cual en el sistema: el nombre de la carpeta, a quién corresponde y los
   archivos de adentro. Nada más: sin precios, sin proveedor, sin bodega.

   Tres tablas:

     compras_carpetas           la carpeta: su nombre (único, igual que en el
                                disco) y para cuántas personas es la compra.
     compras_carpetas_personas  las personas de la compra, una por puesto
                                (persona 1, persona 2...), enlazadas a su RUT.
                                Un cintillo para siete vendedores son siete
                                puestos; un notebook, uno.
     compras_carpetas_archivos  los archivos de cada carpeta, con su huella
                                (sha1 del contenido). La huella es lo que deja
                                volver a subir COMPRAS FINALIZADAS entera cada
                                tanto sin duplicar nada: solo entra lo nuevo.

   Los archivos van a uploads/compras/carpetas/, que está bloqueada para la web
   y se entrega solo por descargar_gestion_compra.php?archivo=ID.
*/

require_once __DIR__ . '/gestion_compras_lib.php';   // GC_DIR_ARCHIVOS, GC_MAX_BYTES, textoGc, quienGc...

const CARP_DIR = GC_DIR_ARCHIVOS . '/carpetas';
/* Tope de personas por compra: el más grande que se ha visto es de siete. */
const CARP_MAX_PERSONAS = 60;

function asegurarTablasCarpetas(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS compras_carpetas (
            id INT AUTO_INCREMENT PRIMARY KEY,
            nombre VARCHAR(200) NOT NULL,
            usuario VARCHAR(180) DEFAULT NULL,
            creado_por VARCHAR(120) DEFAULT NULL,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            actualizado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_carpeta_nombre (nombre)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS compras_carpetas_archivos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            carpeta_id INT NOT NULL,
            nombre VARCHAR(255) NOT NULL,
            ruta VARCHAR(255) NOT NULL,
            sha1 CHAR(40) NOT NULL,
            bytes INT DEFAULT NULL,
            subido_por VARCHAR(120) DEFAULT NULL,
            subido_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_archivo_carpeta_sha1 (carpeta_id, sha1),
            KEY idx_archivo_carpeta (carpeta_id),
            CONSTRAINT fk_cca_carpeta FOREIGN KEY (carpeta_id)
                REFERENCES compras_carpetas (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* A quién corresponde, por su RUT: la llave de usuarios. Con esto la ficha
       de la persona en usuarios.php muestra sus compras. "usuario" queda como
       el nombre escrito, por si la persona se borra algún día del maestro. */
    gcAgregarColumnaSiFalta($pdo, 'compras_carpetas', 'usuario_rut', 'BIGINT DEFAULT NULL');
    try {
        $hay = $pdo->query("SHOW INDEX FROM compras_carpetas WHERE Key_name = 'idx_carpeta_rut'")->fetch();
        if (!$hay) $pdo->exec("ALTER TABLE compras_carpetas ADD KEY idx_carpeta_rut (usuario_rut)");
    } catch (Throwable $e) {
        /* Sin el índice igual funciona, solo más lento. */
    }

    /* Las carpetas a las que se les escribió la persona a mano antes de que
       existiera el enlace: si el nombre escrito es exactamente el de una sola
       persona del maestro, quedan enlazadas a su RUT. Si hay dos con ese
       nombre, o ninguna, no se adivina: se elige en la carpeta. */
    try {
        $sueltas = $pdo->query("SELECT id, usuario FROM compras_carpetas
                                 WHERE usuario_rut IS NULL AND usuario IS NOT NULL AND TRIM(usuario) <> ''")->fetchAll(PDO::FETCH_ASSOC);
        if ($sueltas) {
            $buscar = $pdo->prepare("SELECT rut, nombre FROM usuarios WHERE TRIM(nombre) = ?");
            $enlazar = $pdo->prepare("UPDATE compras_carpetas SET usuario_rut = ?, usuario = ? WHERE id = ?");
            foreach ($sueltas as $s) {
                $buscar->execute([trim((string)$s['usuario'])]);
                $halladas = $buscar->fetchAll(PDO::FETCH_ASSOC);
                if (count($halladas) === 1) $enlazar->execute([$halladas[0]['rut'], trim((string)$halladas[0]['nombre']), (int)$s['id']]);
            }
        }
    } catch (Throwable $e) {
        /* Si no se puede, quedan para elegirlas a mano. */
    }

    /* Para cuántas personas es la compra, y quiénes son. */
    gcAgregarColumnaSiFalta($pdo, 'compras_carpetas', 'cantidad_personas', 'INT NOT NULL DEFAULT 1');
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS compras_carpetas_personas (
            id INT AUTO_INCREMENT PRIMARY KEY,
            carpeta_id INT NOT NULL,
            posicion INT NOT NULL,
            rut BIGINT NOT NULL,
            nombre VARCHAR(150) DEFAULT NULL,
            UNIQUE KEY uq_carpeta_posicion (carpeta_id, posicion),
            KEY idx_persona_rut (rut),
            CONSTRAINT fk_ccp_carpeta FOREIGN KEY (carpeta_id)
                REFERENCES compras_carpetas (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* Un puesto puede ser una sucursal en vez de una persona (la TV de una
       sucursal, los PC de Casa Matriz): el RUT queda vacío y va la sucursal. */
    gcAgregarColumnaSiFalta($pdo, 'compras_carpetas_personas', 'sucursal', 'VARCHAR(120) DEFAULT NULL');
    try {
        $col = $pdo->query("SHOW COLUMNS FROM compras_carpetas_personas WHERE Field = 'rut'")->fetch(PDO::FETCH_ASSOC);
        if ($col && strtoupper((string)$col['Null']) === 'NO') {
            $pdo->exec("ALTER TABLE compras_carpetas_personas MODIFY rut BIGINT DEFAULT NULL");
        }
    } catch (Throwable $e) {
        /* Si no se pudo, las sucursales no se pueden guardar hasta la próxima. */
    }

    /* Cuándo se compró y cuánto costó, para el informe del mes. Se leen solos de
       la factura en PDF de la carpeta; si no hay una legible, se escriben a mano.
       valores_origen: 'factura' (leído) o 'mano' (escrito: ya no se pisa). */
    gcAgregarColumnaSiFalta($pdo, 'compras_carpetas', 'fecha_compra', 'DATE DEFAULT NULL');
    gcAgregarColumnaSiFalta($pdo, 'compras_carpetas', 'monto_neto', 'DECIMAL(14,0) DEFAULT NULL');
    gcAgregarColumnaSiFalta($pdo, 'compras_carpetas', 'monto_total', 'DECIMAL(14,0) DEFAULT NULL');
    gcAgregarColumnaSiFalta($pdo, 'compras_carpetas', 'proveedor', 'VARCHAR(150) DEFAULT NULL');
    gcAgregarColumnaSiFalta($pdo, 'compras_carpetas', 'facturas', 'VARCHAR(255) DEFAULT NULL');
    gcAgregarColumnaSiFalta($pdo, 'compras_carpetas', 'valores_origen', 'VARCHAR(10) DEFAULT NULL');
    /* El número de la orden de compra: sale del nombre de los archivos ("OC 124535.pdf")
       o de la factura ("Orden de Compra 124731"). Escrito a mano, ya no se pisa. */
    gcAgregarColumnaSiFalta($pdo, 'compras_carpetas', 'numero_oc', 'VARCHAR(100) DEFAULT NULL');
    gcAgregarColumnaSiFalta($pdo, 'compras_carpetas', 'oc_a_mano', 'TINYINT(1) NOT NULL DEFAULT 0');

    /* Las que tenían una sola persona (usuario_rut, de antes): esa persona pasa
       a ser la persona 1, y las columnas viejas quedan vacías para que esto
       no se repita. Desde ahora usuario y usuario_rut no se usan. */
    try {
        $viejas = $pdo->query("SELECT id, usuario, usuario_rut FROM compras_carpetas WHERE usuario_rut IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
        if ($viejas) {
            $poner = $pdo->prepare("INSERT IGNORE INTO compras_carpetas_personas (carpeta_id, posicion, rut, nombre) VALUES (?, 0, ?, ?)");
            $limpiar = $pdo->prepare("UPDATE compras_carpetas SET usuario = NULL, usuario_rut = NULL WHERE id = ?");
            foreach ($viejas as $v) {
                $poner->execute([(int)$v['id'], $v['usuario_rut'], $v['usuario']]);
                $limpiar->execute([(int)$v['id']]);
            }
        }
    } catch (Throwable $e) {
        /* Si no se pudo, se intenta de nuevo la próxima vez. */
    }
}

/* El "activo" del maestro: bloqueado en No (o vacío). */
function condicionActivoCarpetas(string $alias = ''): string
{
    $c = $alias !== '' ? $alias . '.bloqueado' : 'bloqueado';
    return "($c IS NULL OR TRIM($c) = '' OR LOWER(TRIM($c)) IN ('no', '0', 'activo'))";
}

/* Los usuarios activos, para elegir a quién corresponde una carpeta. */
function usuariosActivosCarpetas(PDO $pdo): array
{
    $salida = [];
    try {
        $st = $pdo->query("SELECT rut, nombre, cargo, area, sucursal FROM usuarios
                            WHERE nombre IS NOT NULL AND TRIM(nombre) <> '' AND " . condicionActivoCarpetas() . "
                            ORDER BY nombre");
        foreach ($st as $u) {
            $salida[] = [
                'rut' => (string)$u['rut'],
                'nombre' => trim((string)$u['nombre']),
                'detalle' => detallePersonaCarpetas($u),
            ];
        }
    } catch (Throwable $e) {
        return [];
    }
    return $salida;
}

/*
   Las sucursales que se pueden elegir: Casa Matriz (que no está en el maestro
   de sucursales) y las del maestro, en su orden de norte a sur.
*/
function sucursalesCarpetas(PDO $pdo): array
{
    $lista = ['Casa Matriz'];
    try {
        foreach ($pdo->query("SELECT nombre FROM sucursales ORDER BY orden, nombre")->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $n = trim((string)$n);
            if ($n === '') continue;
            $ya = false;
            foreach ($lista as $l) { if (normalizarProductoGc($l) === normalizarProductoGc($n)) { $ya = true; break; } }
            if (!$ya) $lista[] = $n;
        }
    } catch (Throwable $e) {
        /* Sin el maestro, queda Casa Matriz. */
    }
    return $lista;
}

/* "Gerente · Ventas · Casa Matriz": para distinguir a dos con el mismo nombre. */
function detallePersonaCarpetas(array $u): string
{
    $partes = array_filter([trim((string)($u['cargo'] ?? '')), trim((string)($u['area'] ?? '')), trim((string)($u['sucursal'] ?? ''))],
        fn($x) => $x !== '');
    return implode(' · ', $partes);
}

/*
   Lo que se respalda. Es amplio a propósito: en una carpeta de compra hay
   PDF, escaneos, planillas de rendición, notas y correos. Lo que se abre en
   el navegador (PDF e imágenes) se muestra; lo demás se descarga.
*/
function tiposCarpetas(): array
{
    return [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'xlsm' => 'application/vnd.ms-excel.sheet.macroEnabled.12',
        'xls'  => 'application/vnd.ms-excel',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'doc'  => 'application/msword',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'ppt'  => 'application/vnd.ms-powerpoint',
        'txt'  => 'text/plain',
        'csv'  => 'text/csv',
        'msg'  => 'application/vnd.ms-outlook',
        'eml'  => 'message/rfc822',
        'zip'  => 'application/zip',
        'rar'  => 'application/vnd.rar',
        '7z'   => 'application/x-7z-compressed',
    ];
}

/* Lo que se abre en el navegador en vez de descargarse. */
function seVeEnNavegadorCarpetas(string $ext): bool
{
    return in_array(strtolower($ext), ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp'], true);
}

/*
   La carpeta con ese nombre, o una nueva. El nombre es el del disco, así que
   subir dos veces "Notebook Carlos Diaz" cae en la misma carpeta.

   Al crearla se le pone para cuántas personas es si el nombre empieza con un
   número ("4 Mini PC", "2 PC + PANTALLA"), y se busca a la persona en el
   nombre: si trae el nombre y el apellido de alguien del maestro ("Notebook
   Carlos Diaz", "Varinia Lopez Notebook"), queda como persona 1. Si no se
   encuentra o hay dos posibles, queda para elegirla a mano.
*/
function abrirOCrearCarpeta(PDO $pdo, string $nombre): array
{
    $nombre = textoGc($nombre, 200);
    if ($nombre === '') throw new RuntimeException('La carpeta necesita un nombre.');

    $st = $pdo->prepare("SELECT id FROM compras_carpetas WHERE nombre = ? LIMIT 1");
    $st->execute([$nombre]);
    $id = $st->fetchColumn();
    if ($id !== false) return ['id' => (int)$id, 'nueva' => false, 'usuario' => ''];

    $cantidad = preg_match('/^\s*(\d{1,2})\s+\S/u', $nombre, $m) ? max(1, min(CARP_MAX_PERSONAS, (int)$m[1])) : 1;
    $persona = personaEnNombreCarpeta($pdo, $nombre);
    $pdo->prepare("INSERT INTO compras_carpetas (nombre, cantidad_personas, creado_por) VALUES (?, ?, ?)")
        ->execute([$nombre, $cantidad, quienGc()]);
    $id = (int)$pdo->lastInsertId();
    if ($persona) {
        $pdo->prepare("INSERT INTO compras_carpetas_personas (carpeta_id, posicion, rut, nombre) VALUES (?, 0, ?, ?)")
            ->execute([$id, $persona['rut'], $persona['nombre']]);
    }
    return ['id' => $id, 'nueva' => true, 'usuario' => $persona ? $persona['nombre'] : ''];
}

/* La persona activa del maestro cuyo nombre y primer apellido están en el
   texto: ['rut' => ..., 'nombre' => ...], o null si no hay una sola. */
function personaEnNombreCarpeta(PDO $pdo, string $texto): ?array
{
    $palabras = array_flip(preg_split('/\s+/', normalizarProductoGc($texto)));
    $halladas = [];
    foreach (usuariosActivosCarpetas($pdo) as $u) {
        $t = array_values(array_filter(preg_split('/\s+/', normalizarProductoGc($u['nombre']))));
        if (count($t) < 2) continue;
        if (isset($palabras[$t[0]], $palabras[$t[1]])) $halladas[$u['rut']] = $u;
    }
    return count($halladas) === 1 ? reset($halladas) : null;
}

/*
   Para cuántas personas es la compra. Si se baja el número, se sueltan los
   puestos que sobran (los del final).
*/
function fijarCantidadPersonas(PDO $pdo, int $carpetaId, int $cantidad): int
{
    $cantidad = max(1, min(CARP_MAX_PERSONAS, $cantidad));
    $pdo->prepare("UPDATE compras_carpetas SET cantidad_personas = ? WHERE id = ?")->execute([$cantidad, $carpetaId]);
    $pdo->prepare("DELETE FROM compras_carpetas_personas WHERE carpeta_id = ? AND posicion >= ?")->execute([$carpetaId, $cantidad]);
    return $cantidad;
}

/*
   Pone a una persona del maestro (por su RUT) en un puesto de la compra, o lo
   deja vacío (RUT vacío). La misma persona no puede estar dos veces en la
   misma compra.
*/
function asignarPersonaCarpeta(PDO $pdo, int $carpetaId, int $posicion, string $rut, string $sucursal = ''): array
{
    $st = $pdo->prepare("SELECT cantidad_personas FROM compras_carpetas WHERE id = ?");
    $st->execute([$carpetaId]);
    $cantidad = $st->fetchColumn();
    if ($cantidad === false) throw new RuntimeException('Esa carpeta ya no existe.');
    if ($posicion < 0 || $posicion >= (int)$cantidad) throw new RuntimeException('Ese puesto ya no está en la compra.');

    /* Una sucursal: tiene que ser una de la lista. Se puede repetir. */
    $sucursal = trim($sucursal);
    if ($sucursal !== '') {
        $oficial = '';
        foreach (sucursalesCarpetas($pdo) as $s) {
            if (normalizarProductoGc($s) === normalizarProductoGc($sucursal)) { $oficial = $s; break; }
        }
        if ($oficial === '') throw new RuntimeException('Esa sucursal no está en el maestro de sucursales.');
        $pdo->prepare("INSERT INTO compras_carpetas_personas (carpeta_id, posicion, rut, nombre, sucursal) VALUES (?, ?, NULL, NULL, ?)
                       ON DUPLICATE KEY UPDATE rut = NULL, nombre = NULL, sucursal = VALUES(sucursal)")
            ->execute([$carpetaId, $posicion, $oficial]);
        return ['tipo' => 'sucursal', 'rut' => '', 'sucursal' => $oficial, 'nombre' => $oficial, 'detalle' => 'Sucursal'];
    }

    $rut = preg_replace('/\D/', '', $rut);
    if ($rut === '') {
        $pdo->prepare("DELETE FROM compras_carpetas_personas WHERE carpeta_id = ? AND posicion = ?")->execute([$carpetaId, $posicion]);
        return ['tipo' => '', 'rut' => '', 'sucursal' => '', 'nombre' => '', 'detalle' => ''];
    }
    $st = $pdo->prepare("SELECT rut, nombre, cargo, area, sucursal FROM usuarios WHERE rut = ? LIMIT 1");
    $st->execute([$rut]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) throw new RuntimeException('Esa persona no está en el maestro de usuarios.');

    $st = $pdo->prepare("SELECT posicion FROM compras_carpetas_personas WHERE carpeta_id = ? AND rut = ? AND posicion <> ?");
    $st->execute([$carpetaId, $rut, $posicion]);
    $otra = $st->fetchColumn();
    if ($otra !== false) throw new RuntimeException(trim((string)$u['nombre']) . ' ya está en esta compra (persona ' . ((int)$otra + 1) . ').');

    $pdo->prepare("INSERT INTO compras_carpetas_personas (carpeta_id, posicion, rut, nombre, sucursal) VALUES (?, ?, ?, ?, NULL)
                   ON DUPLICATE KEY UPDATE rut = VALUES(rut), nombre = VALUES(nombre), sucursal = NULL")
        ->execute([$carpetaId, $posicion, $u['rut'], trim((string)$u['nombre'])]);
    return ['tipo' => 'persona', 'rut' => (string)$u['rut'], 'sucursal' => '', 'nombre' => trim((string)$u['nombre']), 'detalle' => detallePersonaCarpetas($u)];
}

/*
   Guarda un archivo dentro de una carpeta. Si ya estaba (mismo contenido,
   aunque tenga otro nombre), no se guarda otra vez.

   Devuelve 'guardado' o 'ya_estaba'.
*/
function guardarArchivoEnCarpeta(PDO $pdo, int $carpetaId, array $archivo): string
{
    $error = (int)($archivo['error'] ?? UPLOAD_ERR_NO_FILE);
    if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        throw new RuntimeException('Supera el máximo que acepta el servidor (' . ini_get('upload_max_filesize') . ').');
    }
    $tmp = (string)($archivo['tmp_name'] ?? '');
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
        throw new RuntimeException('No llegó el archivo. Intenta de nuevo.');
    }

    $nombre = textoGc(basename((string)$archivo['name']), 255);
    $ext = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
    if (!isset(tiposCarpetas()[$ext])) {
        throw new RuntimeException('Ese tipo de archivo no se respalda' . ($ext !== '' ? ' (.' . $ext . ')' : '') . '.');
    }
    if ((int)($archivo['size'] ?? 0) > GC_MAX_BYTES) {
        throw new RuntimeException('Supera el máximo de 25 MB.');
    }
    /* Por dentro tiene que ser un documento, no un programa ni una página. */
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $mime = (string)finfo_file($finfo, $tmp);
            finfo_close($finfo);
            if (in_array($mime, ['application/x-dosexec', 'application/x-msdownload', 'application/x-executable',
                                 'text/x-php', 'application/x-php', 'text/html', 'application/javascript',
                                 'text/javascript', 'application/x-sh', 'text/x-shellscript'], true)) {
                throw new RuntimeException('El contenido no corresponde a un documento.');
            }
        }
    }

    $sha1 = (string)sha1_file($tmp);
    $st = $pdo->prepare("SELECT COUNT(*) FROM compras_carpetas_archivos WHERE carpeta_id = ? AND sha1 = ?");
    $st->execute([$carpetaId, $sha1]);
    if ((int)$st->fetchColumn() > 0) return 'ya_estaba';

    $dir = __DIR__ . '/' . CARP_DIR;
    if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
        throw new RuntimeException('No se pudo crear la carpeta ' . CARP_DIR . '.');
    }
    $base = nombreArchivoSeguroGc(pathinfo($nombre, PATHINFO_FILENAME));
    $guardado = 'c' . $carpetaId . '_' . date('Ymd_His') . '_' . ($base !== '' ? $base : 'archivo')
              . '_' . bin2hex(random_bytes(3)) . ($ext !== '' ? '.' . $ext : '');
    $bytes = (int)filesize($tmp);
    if (!move_uploaded_file($tmp, $dir . '/' . $guardado)) {
        throw new RuntimeException('No se pudo guardar el archivo.');
    }

    try {
        $pdo->prepare("INSERT INTO compras_carpetas_archivos (carpeta_id, nombre, ruta, sha1, bytes, subido_por)
                       VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$carpetaId, $nombre, CARP_DIR . '/' . $guardado, $sha1, $bytes, quienGc()]);
    } catch (Throwable $e) {
        @unlink($dir . '/' . $guardado);
        throw $e;
    }
    /* La carpeta se mueve arriba en "lo último que se subió". */
    $pdo->prepare("UPDATE compras_carpetas SET actualizado_en = CURRENT_TIMESTAMP WHERE id = ?")->execute([$carpetaId]);
    /* Si es una factura, la fecha y el monto de la carpeta se leen de ella. */
    if ($ext === 'pdf') {
        try { leerValoresDeFacturas($pdo, $carpetaId); } catch (Throwable $e) { /* se puede escribir a mano */ }
    }
    return 'guardado';
}

/* =========================================================
   FECHA Y MONTO DE LA COMPRA, LEÍDOS DE LA FACTURA
   Las facturas electrónicas en PDF traen el texto: de ahí salen el número, la
   fecha, el proveedor, el neto y el total. Cada proveedor las arma distinto
   (Kompu "Neto $ 50.700", N y N "Total Neto 1,287,312", Paris solo "MONTO
   TOTAL"), así que se buscan las formas que se han visto. Las órdenes de compra
   escaneadas no traen texto: esas carpetas se completan a mano.
   ========================================================= */
function textoPdfCarpetas(string $ruta, string $modo): string
{
    if (!function_exists('exec')) return '';
    foreach (['pdftotext', 'C:\\Program Files\\Git\\mingw64\\bin\\pdftotext.exe', 'C:\\xampp\\pdftotext.exe'] as $bin) {
        if (strpos($bin, ':') !== false && !is_file($bin)) continue;
        $exe = (strpos($bin, ' ') !== false) ? '"' . $bin . '"' : $bin;
        $lineas = [];
        $codigo = 1;
        @exec($exe . ' ' . $modo . ' -enc UTF-8 ' . escapeshellarg($ruta) . ' - 2>&1', $lineas, $codigo);
        if ($codigo !== 0) continue;
        return implode("\n", $lineas);
    }
    return '';
}

/* "50.700", "1,287,312" o "$ 877.788" -> 877788. Son pesos: sin decimales. */
function montoClpCarpetas(string $s): ?float
{
    $s = preg_replace('/[^\d,\.]/', '', $s);
    if ($s === '') return null;
    if (preg_match('/^\d{1,3}([\.,]\d{3})+$/', $s)) return (float)preg_replace('/[\.,]/', '', $s);
    if (preg_match('/^\d+$/', $s)) return (float)$s;
    if (preg_match('/^(\d+)[\.,]\d{1,2}$/', $s, $m)) return (float)$m[1];
    return null;
}

/* Lo que dice una factura, o null si el PDF no es una factura legible. */
function leerFacturaCarpetas(string $ruta): ?array
{
    $raw = textoPdfCarpetas($ruta, '-raw');
    $lay = textoPdfCarpetas($ruta, '-layout');
    $todo = $lay . "\n" . $raw;
    if (!preg_match('/FACTURA\s+ELECTR/iu', $todo)) return null;

    $r = ['numero' => '', 'fecha' => null, 'neto' => null, 'total' => null, 'proveedor' => '', 'oc' => ''];
    /* La orden de compra a la que responde: "124731 Orden de Compra 124731" o
       "ORDEN DE COMPRA 124731" (Kompu). */
    if (preg_match('/ORDEN\s+DE\s+COMPRA\s*:?\s*N?[º°o]?\s*(\d{5,8})\b/iu', $raw, $m)
        || preg_match('/\b(\d{5,8})\s+Orden\s+de\s+Compra\b/iu', $raw, $m)) $r['oc'] = $m[1];
    if (preg_match('/FACTURA\s+ELECTR[OÓ]NICA.{0,250}?N\s*[º°o]?\.?\s*:?\s*(\d{2,12})/isu', $lay, $m)) $r['numero'] = $m[1];

    if (preg_match('/Fecha(?:\s+de)?(?:\s+emisi[oó]n)?\s*:?\s*(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})/iu', $lay, $m)) {
        $r['fecha'] = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    } elseif (preg_match('/(\d{1,2})\s+de\s+(enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|octubre|noviembre|diciembre)\s+(?:de|del)\s+(\d{4})/iu', $lay, $m)) {
        $meses = ['enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6, 'julio' => 7,
                  'agosto' => 8, 'septiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12];
        $r['fecha'] = sprintf('%04d-%02d-%02d', $m[3], $meses[mb_strtolower($m[2], 'UTF-8')], $m[1]);
    }

    /* El neto: "Neto $ 50.700" o "Total Neto ... 1,287,312". */
    foreach ([$raw, $lay] as $texto) {
        if ($r['neto'] === null && preg_match('/(?:Total\s+|Monto\s+)?Neto\b[^\d\n]{0,120}?([\d][\d\.,]{2,})/iu', $texto, $m)) $r['neto'] = montoClpCarpetas($m[1]);
    }
    /* El total: el último "Total $ ..." o "MONTO TOTAL ..." del documento. */
    if (preg_match_all('/(?:MONTO\s+)?\bTOTAL\b\s*:?\s*\$?\s*([\d][\d\.,]{2,})/iu', $raw, $mm)) $r['total'] = montoClpCarpetas(end($mm[1]));

    /* Hay facturas que no traen la línea del neto (la de los toner de Kompu): se
       suman los precios de las líneas del detalle ("3,000 [TN411BK] ... $ 53.210 $ 159.630"). */
    if ($r['neto'] === null && $r['total'] === null
        && preg_match_all('/^\s*\d+[\.,]\d{3}\s+\[.*\$\s*[\d\.,]+\s+\$\s*([\d\.,]+)\s*$/mu', $raw, $lineas)) {
        $suma = 0;
        foreach ($lineas[1] as $p) $suma += (float)montoClpCarpetas($p);
        if ($suma > 0) $r['neto'] = $suma;
    }

    /* Lo que falte se saca del otro con el IVA (19%). */
    if ($r['neto'] === null && $r['total'] !== null) $r['neto'] = round($r['total'] / 1.19);
    if ($r['total'] === null && $r['neto'] !== null) $r['total'] = round($r['neto'] * 1.19);
    /* Un neto más grande que el total es una lectura equivocada. */
    if ($r['neto'] !== null && $r['total'] !== null && $r['neto'] > $r['total']) $r['neto'] = round($r['total'] / 1.19);

    /* El proveedor: la primera línea con texto, sin el RUT. Paris y otras grandes
       tiendas ponen el RUT primero: entonces la línea que sigue. */
    foreach (preg_split('/\R/u', $lay) as $linea) {
        $linea = trim(preg_replace('/\s{2,}.*$/u', '', trim($linea)));
        $linea = trim(preg_replace('/R\.?\s*U\.?\s*T\.?.*$/iu', '', $linea));
        if ($linea === '' || stripos($linea, 'FACTURA') !== false) continue;
        $r['proveedor'] = mb_substr($linea, 0, 150, 'UTF-8');
        break;
    }
    if ($r['neto'] === null && $r['fecha'] === null) return null;
    return $r;
}

/*
   Lee las facturas de la carpeta y le pone la fecha y el monto. Una misma factura
   subida dos veces cuenta una vez; dos facturas distintas se suman. Si los
   valores se escribieron a mano, no se pisan.
*/
function leerValoresDeFacturas(PDO $pdo, int $carpetaId): bool
{
    $st = $pdo->prepare("SELECT valores_origen, oc_a_mano FROM compras_carpetas WHERE id = ?");
    $st->execute([$carpetaId]);
    $estado = $st->fetch(PDO::FETCH_ASSOC) ?: ['valores_origen' => '', 'oc_a_mano' => 0];

    $st = $pdo->prepare("SELECT ruta, nombre FROM compras_carpetas_archivos WHERE carpeta_id = ? ORDER BY subido_en, id");
    $st->execute([$carpetaId]);
    $facturas = [];
    $ocs = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
        /* La OC por el nombre del archivo: "OC 124535.pdf", "OC123773.pdf",
           "FC 33 - 1330 OC 124535.pdf". */
        if (preg_match('/\bO\.?\s?C\.?\s*-?\s*N?[º°o]?\s*(\d{5,8})\b/iu', (string)$a['nombre'], $m)) $ocs[$m[1]] = true;
        if (strtolower(pathinfo((string)$a['nombre'], PATHINFO_EXTENSION)) !== 'pdf') continue;
        $ruta = __DIR__ . '/' . ltrim((string)$a['ruta'], '/');
        if (!is_file($ruta)) continue;
        $f = leerFacturaCarpetas($ruta);
        if (!$f) continue;
        if ($f['oc'] !== '') $ocs[$f['oc']] = true;
        $clave = $f['numero'] !== '' ? $f['numero'] : sha1((string)$f['neto'] . (string)$f['fecha']);
        if (!isset($facturas[$clave])) $facturas[$clave] = $f;
    }

    /* La OC se guarda aparte del monto: escribir el monto a mano no la congela. */
    if ((int)$estado['oc_a_mano'] !== 1) {
        $lista = array_keys($ocs);
        sort($lista);
        $pdo->prepare("UPDATE compras_carpetas SET numero_oc = ? WHERE id = ?")
            ->execute([$lista ? mb_substr(implode(', ', $lista), 0, 100, 'UTF-8') : null, $carpetaId]);
    }
    if ((string)$estado['valores_origen'] === 'mano') return false;

    if (!$facturas) {
        $pdo->prepare("UPDATE compras_carpetas SET fecha_compra = NULL, monto_neto = NULL, monto_total = NULL,
                              proveedor = NULL, facturas = NULL, valores_origen = NULL WHERE id = ?")->execute([$carpetaId]);
        return false;
    }
    $fechas = array_values(array_filter(array_column($facturas, 'fecha')));
    sort($fechas);
    $neto = array_sum(array_map(fn($f) => (float)$f['neto'], $facturas));
    $total = array_sum(array_map(fn($f) => (float)$f['total'], $facturas));
    $proveedores = array_values(array_unique(array_filter(array_column($facturas, 'proveedor'))));
    $numeros = array_values(array_filter(array_column($facturas, 'numero')));
    $pdo->prepare("UPDATE compras_carpetas SET fecha_compra = ?, monto_neto = ?, monto_total = ?, proveedor = ?,
                          facturas = ?, valores_origen = 'factura' WHERE id = ?")
        ->execute([
            $fechas[0] ?? null,
            $neto > 0 ? $neto : null,
            $total > 0 ? $total : null,
            $proveedores ? mb_substr(implode(' / ', $proveedores), 0, 150, 'UTF-8') : null,
            $numeros ? mb_substr(implode(', ', $numeros), 0, 255, 'UTF-8') : null,
            $carpetaId,
        ]);
    return true;
}

/*
   Fecha y monto escritos a mano (cuando no hay factura legible, o para
   corregirla). Con todo vacío, la carpeta vuelve a leer sus facturas.
*/
function guardarValoresAMano(PDO $pdo, int $carpetaId, string $fecha, string $neto, string $proveedor): void
{
    $fecha = trim($fecha);
    $netoNum = montoClpCarpetas($neto);
    $proveedor = trim($proveedor);
    if ($fecha === '' && $netoNum === null && $proveedor === '') {
        $pdo->prepare("UPDATE compras_carpetas SET valores_origen = NULL WHERE id = ?")->execute([$carpetaId]);
        leerValoresDeFacturas($pdo, $carpetaId);
        return;
    }
    if ($fecha !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) throw new RuntimeException('La fecha no es válida.');
    if (trim($neto) !== '' && $netoNum === null) throw new RuntimeException('El monto no es válido: escríbelo como 50.700 o 50700.');
    $pdo->prepare("UPDATE compras_carpetas SET fecha_compra = ?, monto_neto = ?, monto_total = ?, proveedor = ?,
                          valores_origen = 'mano' WHERE id = ?")
        ->execute([$fecha !== '' ? $fecha : null, $netoNum, $netoNum !== null ? round($netoNum * 1.19) : null,
                   $proveedor !== '' ? mb_substr($proveedor, 0, 150, 'UTF-8') : null, $carpetaId]);
}

/* El número de OC escrito a mano. Vacío vuelve a sacarlo de los archivos. */
function guardarOcAMano(PDO $pdo, int $carpetaId, string $oc): void
{
    $oc = trim(preg_replace('/\s+/u', ' ', $oc));
    if ($oc === '') {
        $pdo->prepare("UPDATE compras_carpetas SET oc_a_mano = 0 WHERE id = ?")->execute([$carpetaId]);
        leerValoresDeFacturas($pdo, $carpetaId);
        return;
    }
    $pdo->prepare("UPDATE compras_carpetas SET numero_oc = ?, oc_a_mano = 1 WHERE id = ?")
        ->execute([mb_substr($oc, 0, 100, 'UTF-8'), $carpetaId]);
}

/* Todas las carpetas con sus archivos, para pintar el explorador. */
function listarCarpetas(PDO $pdo): array
{
    $carpetas = [];
    foreach ($pdo->query("SELECT id, nombre, usuario, cantidad_personas, creado_en, actualizado_en,
                                 fecha_compra, monto_neto, monto_total, proveedor, facturas, valores_origen,
                                 numero_oc, oc_a_mano
                            FROM compras_carpetas") as $c) {
        $cantidad = max(1, (int)$c['cantidad_personas']);
        $carpetas[(int)$c['id']] = [
            'id' => (int)$c['id'],
            'nombre' => (string)$c['nombre'],
            'cantidad' => $cantidad,
            /* Un puesto por persona; null = todavía sin elegir. */
            'personas' => array_fill(0, $cantidad, null),
            /* Escrito a mano antes del enlace y que no calzó con nadie: se muestra
               como pista en la persona 1. */
            'suelto' => trim((string)($c['usuario'] ?? '')),
            'creada' => (string)$c['creado_en'],
            'cambio' => (string)$c['actualizado_en'],
            'archivos' => [],
            /* Para el informe del mes: cuándo y cuánto, y de dónde salió. */
            'fecha_compra' => (string)($c['fecha_compra'] ?? ''),
            'neto' => $c['monto_neto'] !== null ? (float)$c['monto_neto'] : null,
            'total' => $c['monto_total'] !== null ? (float)$c['monto_total'] : null,
            'proveedor' => (string)($c['proveedor'] ?? ''),
            'facturas' => (string)($c['facturas'] ?? ''),
            'origen' => (string)($c['valores_origen'] ?? ''),
            'oc' => (string)($c['numero_oc'] ?? ''),
            'oc_mano' => (int)($c['oc_a_mano'] ?? 0) === 1,
        ];
    }
    /* El nombre de cada persona sale del maestro: si se lo corrigen, la carpeta
       lo muestra corregido. El guardado en la tabla es solo de respaldo. */
    foreach ($pdo->query("SELECT p.carpeta_id, p.posicion, p.rut, p.nombre AS guardado, p.sucursal AS para_sucursal,
                                 u.nombre, u.cargo, u.area, u.sucursal
                            FROM compras_carpetas_personas p
                            LEFT JOIN usuarios u ON u.rut = p.rut") as $p) {
        $cid = (int)$p['carpeta_id'];
        $pos = (int)$p['posicion'];
        if (!isset($carpetas[$cid]) || $pos >= $carpetas[$cid]['cantidad']) continue;
        if (trim((string)$p['para_sucursal']) !== '') {
            $carpetas[$cid]['personas'][$pos] = [
                'tipo' => 'sucursal', 'rut' => '', 'sucursal' => (string)$p['para_sucursal'],
                'nombre' => (string)$p['para_sucursal'], 'detalle' => 'Sucursal',
            ];
            continue;
        }
        $carpetas[$cid]['personas'][$pos] = [
            'tipo' => 'persona',
            'sucursal' => '',
            'rut' => (string)$p['rut'],
            'nombre' => trim((string)($p['nombre'] ?? '')) !== '' ? trim((string)$p['nombre']) : (string)$p['guardado'],
            'detalle' => $p['nombre'] !== null ? detallePersonaCarpetas($p) : '',
        ];
    }
    foreach ($pdo->query("SELECT id, carpeta_id, nombre, bytes, sha1, subido_en FROM compras_carpetas_archivos ORDER BY nombre") as $a) {
        $cid = (int)$a['carpeta_id'];
        if (!isset($carpetas[$cid])) continue;
        $carpetas[$cid]['archivos'][] = [
            'id' => (int)$a['id'],
            'nombre' => (string)$a['nombre'],
            'bytes' => (int)$a['bytes'],
            'fecha' => (string)$a['subido_en'],
            /* La huella deja que la pantalla no vuelva a mandar lo que ya está. */
            'sha1' => (string)$a['sha1'],
        ];
    }
    $lista = array_values($carpetas);
    /* La última carpeta que se subió, primero. Con la misma hora (se suben
       varias de una vez), la que entró después. */
    usort($lista, function ($a, $b) {
        return strcmp($b['creada'], $a['creada']) ?: ($b['id'] <=> $a['id']);
    });
    return $lista;
}

/*
   Las carpetas de compras de una persona, con sus archivos. Es lo que muestra
   la pestaña "Compras" de la ficha en usuarios.php.
*/
function carpetasDeUsuario(PDO $pdo, string $rut): array
{
    $rut = preg_replace('/\D/', '', $rut);
    if ($rut === '') return [];
    try {
        $st = $pdo->prepare("SELECT DISTINCT c.id, c.nombre, c.creado_en FROM compras_carpetas c
                               JOIN compras_carpetas_personas p ON p.carpeta_id = c.id
                              WHERE p.rut = ? ORDER BY c.creado_en DESC, c.nombre");
        $st->execute([$rut]);
        $carpetas = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$carpetas) return [];
        $stA = $pdo->prepare("SELECT id, nombre, bytes FROM compras_carpetas_archivos WHERE carpeta_id = ? ORDER BY nombre");
        $salida = [];
        foreach ($carpetas as $c) {
            $stA->execute([(int)$c['id']]);
            $salida[] = [
                'id' => (int)$c['id'],
                'nombre' => (string)$c['nombre'],
                'fecha' => (string)$c['creado_en'],
                'archivos' => array_map(fn($a) => ['id' => (int)$a['id'], 'nombre' => (string)$a['nombre'], 'bytes' => (int)$a['bytes']],
                                        $stA->fetchAll(PDO::FETCH_ASSOC)),
            ];
        }
        return $salida;
    } catch (Throwable $e) {
        /* Si las tablas todavía no existen, la persona no tiene carpetas. */
        return [];
    }
}

/* Los valores de una carpeta, con los mismos nombres que usa listarCarpetas(). */
function valoresCarpeta(PDO $pdo, int $carpetaId): array
{
    $st = $pdo->prepare("SELECT fecha_compra, monto_neto, monto_total, proveedor, facturas, valores_origen, numero_oc, oc_a_mano
                           FROM compras_carpetas WHERE id = ?");
    $st->execute([$carpetaId]);
    $c = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'fecha_compra' => (string)($c['fecha_compra'] ?? ''),
        'neto' => isset($c['monto_neto']) ? (float)$c['monto_neto'] : null,
        'total' => isset($c['monto_total']) ? (float)$c['monto_total'] : null,
        'proveedor' => (string)($c['proveedor'] ?? ''),
        'facturas' => (string)($c['facturas'] ?? ''),
        'origen' => (string)($c['valores_origen'] ?? ''),
        'oc' => (string)($c['numero_oc'] ?? ''),
        'oc_mano' => (int)($c['oc_a_mano'] ?? 0) === 1,
    ];
}

/*
   EL INFORME DEL MES
   Las compras de un mes son las carpetas cuya fecha de compra (la de la factura)
   cae en ese mes. Cada una con para quién es y en qué sucursal: de la persona
   sale su sucursal del maestro de usuarios; si la compra es para una sucursal,
   esa. Las carpetas sin fecha no entran: se avisan aparte para completarlas.
*/
function informeMensualCarpetas(PDO $pdo, int $anio, int $mes): array
{
    $st = $pdo->prepare("SELECT id, nombre, fecha_compra, monto_neto, monto_total, proveedor, facturas, valores_origen, numero_oc
                           FROM compras_carpetas
                          WHERE YEAR(fecha_compra) = ? AND MONTH(fecha_compra) = ?
                          ORDER BY fecha_compra, nombre");
    $st->execute([$anio, $mes]);
    $filas = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $filas[(int)$c['id']] = $c + ['personas' => [], 'sucursales' => []];
    }
    if ($filas) {
        $ids = implode(',', array_map('intval', array_keys($filas)));
        foreach ($pdo->query("SELECT p.carpeta_id, p.nombre AS guardado, p.sucursal AS para_sucursal, u.nombre, u.sucursal
                                FROM compras_carpetas_personas p
                                LEFT JOIN usuarios u ON u.rut = p.rut
                               WHERE p.carpeta_id IN ($ids) ORDER BY p.posicion") as $p) {
            $cid = (int)$p['carpeta_id'];
            if (trim((string)$p['para_sucursal']) !== '') {
                $filas[$cid]['personas'][] = (string)$p['para_sucursal'];
                $filas[$cid]['sucursales'][] = (string)$p['para_sucursal'];
                continue;
            }
            $filas[$cid]['personas'][] = trim((string)($p['nombre'] ?? '')) !== '' ? trim((string)$p['nombre']) : (string)$p['guardado'];
            if (trim((string)$p['sucursal']) !== '') $filas[$cid]['sucursales'][] = trim((string)$p['sucursal']);
        }
    }
    $sinFecha = $pdo->query("SELECT nombre FROM compras_carpetas WHERE fecha_compra IS NULL ORDER BY nombre")->fetchAll(PDO::FETCH_COLUMN);
    return ['filas' => array_values($filas), 'sin_fecha' => $sinFecha];
}

/* Los meses que tienen compras, del más nuevo al más viejo: "2026-09" => cuántas. */
function mesesConComprasCarpetas(PDO $pdo): array
{
    $meses = [];
    foreach ($pdo->query("SELECT DATE_FORMAT(fecha_compra, '%Y-%m') m, COUNT(*) n FROM compras_carpetas
                           WHERE fecha_compra IS NOT NULL GROUP BY m ORDER BY m DESC") as $r) {
        $meses[(string)$r['m']] = (int)$r['n'];
    }
    return $meses;
}