<?php
/* =========================================================
   SECCIONES DE REPARTO CREADAS DESDE LA PÁGINA
   Starlink y Licencias Microsoft tienen su lector propio porque hay que
   enseñarle al sistema a leer cada PDF. Para todo lo demás —telefonía,
   arriendos, seguros, lo que aparezca— esta parte permite crear una sección
   desde la misma página, sin programar.

   Cada sección guarda una factura por mes y el reparto por sucursal. Los
   montos NO se calculan ni se estiman: se escribe lo que dice el documento y
   el sistema solo comprueba que la suma dé el total de la factura.
   ========================================================= */

/* Diferencia que se acepta entre el reparto y el total de la factura. */
const SECREP_TOLERANCIA = 5;

function asegurarTablasSecciones(PDO $pdo): void {
    /* Las secciones que el usuario fue creando. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS secciones_reparto (
            id INT AUTO_INCREMENT PRIMARY KEY,
            clave VARCHAR(40) NOT NULL,
            titulo VARCHAR(120) NOT NULL,
            icono VARCHAR(60) NOT NULL DEFAULT 'fa-folder',
            ayuda VARCHAR(200) DEFAULT NULL,
            orden INT NOT NULL DEFAULT 100,
            creado_por VARCHAR(120) DEFAULT NULL,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_clave (clave)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* Una factura por mes dentro de cada sección. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS secciones_reparto_facturas (
            id INT AUTO_INCREMENT PRIMARY KEY,
            seccion_id INT NOT NULL,
            periodo CHAR(7) DEFAULT NULL,
            proveedor VARCHAR(120) DEFAULT NULL,
            factura_numero VARCHAR(60) DEFAULT NULL,
            factura_fecha DATE DEFAULT NULL,
            monto_total DECIMAL(14,2) NOT NULL DEFAULT 0,
            observacion VARCHAR(200) DEFAULT NULL,
            archivo VARCHAR(255) DEFAULT NULL,
            cuadra TINYINT(1) NOT NULL DEFAULT 0,
            creado_por VARCHAR(120) DEFAULT NULL,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_seccion (seccion_id),
            KEY idx_periodo (periodo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* El reparto: una fila por sucursal. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS secciones_reparto_detalle (
            id INT AUTO_INCREMENT PRIMARY KEY,
            factura_id INT NOT NULL,
            sucursal VARCHAR(120) NOT NULL,
            monto DECIMAL(14,2) NOT NULL DEFAULT 0,
            nota VARCHAR(160) DEFAULT NULL,
            KEY idx_factura (factura_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/* "$1.234.567" o "1234567" -> 1234567.0 */
function montoSeccion($valor): float {
    if (is_int($valor) || is_float($valor)) return (float)$valor;
    $texto = trim((string)$valor);
    if ($texto === '') return 0.0;
    if (is_numeric($texto)) return (float)$texto;
    $limpio = preg_replace('/[^0-9]/', '', $texto);
    return $limpio === '' ? 0.0 : (float)$limpio;
}

/* Sin tildes ni mayúsculas, para comparar nombres. */
function normalizarTextoSeccion($valor): string {
    $txt = mb_strtolower(trim((string)$valor), 'UTF-8');
    $txt = str_replace(
        ['á','é','í','ó','ú','ñ','ü','Á','É','Í','Ó','Ú','Ñ','Ü'],
        ['a','e','i','o','u','n','u','a','e','i','o','u','n','u'],
        $txt
    );
    $txt = preg_replace('/[^a-z0-9 ]+/u', ' ', $txt);
    return trim(preg_replace('/\s+/', ' ', $txt));
}

/* La clave con la que se identifica la pestaña. Sale del título y se le
   agrega un número si ya existe otra igual. */
function claveSeccion(PDO $pdo, string $titulo): string {
    $base = preg_replace('/[^a-z0-9]+/', '_', normalizarTextoSeccion($titulo));
    $base = trim((string)$base, '_');
    if ($base === '') $base = 'seccion';
    $base = substr($base, 0, 30);

    $clave = $base;
    $n = 2;
    $st = $pdo->prepare("SELECT COUNT(*) FROM secciones_reparto WHERE clave = ?");
    while (true) {
        $st->execute([$clave]);
        if ((int)$st->fetchColumn() === 0) return $clave;
        $clave = substr($base, 0, 26) . '_' . $n;
        if (++$n > 99) return $base . '_' . time();
    }
}

/* Íconos entre los que elegir, para no tener que saber Font Awesome. */
function iconosSeccion(): array {
    return [
        'fa-file-invoice-dollar' => 'Factura',
        'fa-mobile-screen' => 'Celulares',
        'fa-phone' => 'Teléfono',
        'fa-wifi' => 'Internet',
        'fa-network-wired' => 'Enlaces / red',
        'fa-building' => 'Arriendo',
        'fa-shield-halved' => 'Seguros',
        'fa-truck' => 'Transporte',
        'fa-bolt' => 'Luz / energía',
        'fa-droplet' => 'Agua',
        'fa-cloud' => 'Servicios en la nube',
        'fa-desktop' => 'Equipos',
        'fa-print' => 'Impresoras',
        'fa-box' => 'Insumos',
        'fa-folder' => 'Otro',
    ];
}

function seccionesReparto(PDO $pdo): array {
    asegurarTablasSecciones($pdo);
    return $pdo->query("SELECT * FROM secciones_reparto ORDER BY orden ASC, titulo ASC")->fetchAll(PDO::FETCH_ASSOC);
}

function seccionRepartoPorId(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare("SELECT * FROM secciones_reparto WHERE id = ? LIMIT 1");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function crearSeccionReparto(PDO $pdo, string $titulo, string $icono, string $ayuda): int {
    asegurarTablasSecciones($pdo);
    $titulo = trim($titulo);
    if ($titulo === '') throw new RuntimeException('Ponle un nombre a la sección.');
    if (!array_key_exists($icono, iconosSeccion())) $icono = 'fa-folder';

    $siguiente = (int)$pdo->query("SELECT COALESCE(MAX(orden), 100) + 1 FROM secciones_reparto")->fetchColumn();
    $pdo->prepare("INSERT INTO secciones_reparto (clave, titulo, icono, ayuda, orden, creado_por) VALUES (?, ?, ?, ?, ?, ?)")
        ->execute([
            claveSeccion($pdo, $titulo),
            mb_substr($titulo, 0, 120, 'UTF-8'),
            $icono,
            mb_substr(trim($ayuda), 0, 200, 'UTF-8'),
            $siguiente,
            function_exists('quienBorraPapelera') ? quienBorraPapelera() : 'Sistema',
        ]);
    return (int)$pdo->lastInsertId();
}

/* Las facturas guardadas de una sección, con su reparto ya sumado. */
function facturasSeccion(PDO $pdo, int $seccionId, string $periodo = ''): array {
    $sql = "SELECT * FROM secciones_reparto_facturas WHERE seccion_id = ?";
    $params = [$seccionId];
    if (preg_match('/^\d{4}-\d{2}$/', $periodo)) {
        $sql .= " AND periodo = ?";
        $params[] = $periodo;
    }
    $sql .= " ORDER BY periodo DESC, id DESC";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $facturas = $st->fetchAll(PDO::FETCH_ASSOC);

    foreach ($facturas as &$f) {
        $f['detalle'] = detalleFacturaSeccion($pdo, (int)$f['id']);
        $f['repartido'] = 0.0;
        foreach ($f['detalle'] as $d) $f['repartido'] += (float)$d['monto'];
    }
    unset($f);
    return $facturas;
}

function detalleFacturaSeccion(PDO $pdo, int $facturaId): array {
    $st = $pdo->prepare("SELECT * FROM secciones_reparto_detalle WHERE factura_id = ? ORDER BY sucursal ASC");
    $st->execute([$facturaId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/* Meses que ya tienen algo cargado, para el filtro. */
function periodosSeccion(PDO $pdo, int $seccionId): array {
    $st = $pdo->prepare("SELECT DISTINCT periodo FROM secciones_reparto_facturas WHERE seccion_id = ? AND periodo IS NOT NULL ORDER BY periodo DESC");
    $st->execute([$seccionId]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/* Las sucursales entre las que se reparte. Salen del maestro de usuarios, que
   es el que tiene los nombres que se usan de verdad (Casa Matriz, Peru,
   Valle Grande...), unificando las variantes de escritura. */
function sucursalesParaReparto(PDO $pdo): array {
    $conteo = [];
    try {
        foreach ($pdo->query("SELECT sucursal, COUNT(*) n FROM usuarios WHERE sucursal IS NOT NULL AND TRIM(sucursal) <> '' GROUP BY sucursal") as $f) {
            $nombre = trim((string)$f['sucursal']);
            if ($nombre === '') continue;
            $conteo[normalizarTextoSeccion($nombre)][$nombre] = ($conteo[normalizarTextoSeccion($nombre)][$nombre] ?? 0) + (int)$f['n'];
        }
    } catch (Throwable $e) {
        return [];
    }
    $lista = [];
    foreach ($conteo as $formas) {
        arsort($formas);
        $lista[] = (string)array_key_first($formas);
    }
    usort($lista, function ($a, $b) { return strcasecmp($a, $b); });
    return $lista;
}

/* Cuántas personas tiene cada sucursal: se muestra al lado de cada fila, como
   referencia para quien reparte. No se usa para calcular nada. */
function personasPorSucursalSeccion(PDO $pdo): array {
    $mapa = [];
    try {
        foreach ($pdo->query("SELECT sucursal, COUNT(*) n FROM usuarios WHERE sucursal IS NOT NULL AND TRIM(sucursal) <> '' AND (f_desvinculado IS NULL) GROUP BY sucursal") as $f) {
            $clave = normalizarTextoSeccion((string)$f['sucursal']);
            $mapa[$clave] = ($mapa[$clave] ?? 0) + (int)$f['n'];
        }
    } catch (Throwable $e) {
        // Sin maestro no se muestra la referencia.
    }
    return $mapa;
}

/* El resumen de una sección: cuánto se repartió a cada sucursal en el período
   que se esté mirando. */
function resumenSeccion(array $facturas): array {
    $porSucursal = [];
    $total = 0.0;
    foreach ($facturas as $f) {
        foreach ($f['detalle'] as $d) {
            $sucursal = trim((string)$d['sucursal']) ?: 'Sin sucursal';
            $porSucursal[$sucursal] = ($porSucursal[$sucursal] ?? 0) + (float)$d['monto'];
            $total += (float)$d['monto'];
        }
    }
    uksort($porSucursal, function ($a, $b) {
        $aSin = $a === 'Sin sucursal' ? 1 : 0;
        $bSin = $b === 'Sin sucursal' ? 1 : 0;
        if ($aSin !== $bSin) return $aSin - $bSin;
        return strcasecmp($a, $b);
    });
    return ['por_sucursal' => $porSucursal, 'total' => $total];
}
