<?php
/* =========================================================
   LICENCIAS MICROSOFT — desglose por sucursal
   Las facturas de los proveedores llegan con el total por tipo de licencia,
   pero sin decir qué sucursal usa cada una. Con dos exportes del tenant se
   arma el desglose:

     - CSV de usuarios   -> quién tiene qué licencia (columna "Licenses",
                            varias unidas con "+").
     - CSV de productos  -> cuántas unidades de cada producto compró cada
                            proveedor (columna "Perfil de facturación").

   La sucursal NO sale del tenant: el campo "Office" trae cosas como
   "6 - Santiago". Sale de usuarios.sucursal, cruzando por correo.

   Ojo con el proveedor: el tenant lo dice por SUSCRIPCIÓN, no por usuario.
   De los 30 Microsoft 365 E3, 10 los vende un proveedor y 20 el otro, pero
   no hay forma de saber cuál de los 30 usuarios está en cuál.
   ========================================================= */

/* Diferencia que se acepta entre lo repartido y lo facturado. El reparto es
   exacto por construcción, así que esto solo cubre errores de digitación. */
const LICMS_TOLERANCIA = 5;

function asegurarTablasLicenciasMs(PDO $pdo): void {
    /* El catálogo: son las columnas de la planilla que se entrega. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS licencias_ms_tipos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            nombre VARCHAR(120) NOT NULL,
            facturable TINYINT(1) NOT NULL DEFAULT 1,
            orden INT NOT NULL DEFAULT 100,
            UNIQUE KEY uk_nombre (nombre)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* Cómo escribe cada fuente el mismo producto. Se resuelve una vez y queda,
       igual que la memoria de antenas de Starlink. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS licencias_ms_alias (
            alias VARCHAR(190) NOT NULL PRIMARY KEY,
            tipo_id INT NOT NULL,
            origen VARCHAR(12) NOT NULL DEFAULT 'tenant',
            KEY idx_tipo (tipo_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* El tenant identifica al proveedor con el nombre del perfil de
       facturación ("Licencias On Line S.A", "Partner center billing group
       for commerce root ..."). Acá se le pone el nombre con que se conoce. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS licencias_ms_proveedores (
            perfil VARCHAR(190) NOT NULL PRIMARY KEY,
            proveedor VARCHAR(120) NOT NULL,
            perfil_original VARCHAR(255) DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* Sucursal de los correos que no están en el maestro de usuarios: buzones
       genéricos como informes@, minutas@ o reclamos@. Se dice una vez y queda,
       para no tener que repetirlo todos los meses. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS licencias_ms_correos (
            upn VARCHAR(190) NOT NULL PRIMARY KEY,
            sucursal VARCHAR(120) NOT NULL,
            actualizado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* Qué columna del CSV es cada cosa: se recuerda del mes anterior. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS licencias_ms_config (
            clave VARCHAR(60) NOT NULL PRIMARY KEY,
            valor VARCHAR(190) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* Un cierre mensual. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS licencias_ms_periodos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            periodo CHAR(7) DEFAULT NULL,
            archivo_csv VARCHAR(255) DEFAULT NULL,
            archivo_productos VARCHAR(255) DEFAULT NULL,
            hash_csv CHAR(40) DEFAULT NULL,
            total_asignado DECIMAL(14,2) NOT NULL DEFAULT 0,
            total_facturado DECIMAL(14,2) NOT NULL DEFAULT 0,
            cuadra TINYINT(1) NOT NULL DEFAULT 0,
            creado_por VARCHAR(120) DEFAULT NULL,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_hash (hash_csv),
            KEY idx_periodo (periodo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* La foto del CSV de usuarios, ya explotada a una fila por usuario y
       licencia: así todo lo que viene después es un GROUP BY simple. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS licencias_ms_usuarios (
            id INT AUTO_INCREMENT PRIMARY KEY,
            periodo_id INT NOT NULL,
            upn VARCHAR(220) DEFAULT NULL,
            display_name VARCHAR(220) DEFAULT NULL,
            office_csv VARCHAR(120) DEFAULT NULL,
            licencia_cruda VARCHAR(200) DEFAULT NULL,
            tipo_id INT DEFAULT NULL,
            sucursal VARCHAR(120) DEFAULT NULL,
            area VARCHAR(120) DEFAULT NULL,
            area_csv VARCHAR(120) DEFAULT NULL,
            area_maestro VARCHAR(120) DEFAULT NULL,
            KEY idx_periodo (periodo_id),
            KEY idx_tipo (tipo_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* Cuántas unidades de cada producto pone cada proveedor, del CSV de
       productos. Es lo único que dice quién vende qué. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS licencias_ms_suscripciones (
            id INT AUTO_INCREMENT PRIMARY KEY,
            periodo_id INT NOT NULL,
            tipo_id INT DEFAULT NULL,
            producto_crudo VARCHAR(200) DEFAULT NULL,
            proveedor VARCHAR(120) DEFAULT NULL,
            perfil VARCHAR(190) DEFAULT NULL,
            compradas INT NOT NULL DEFAULT 0,
            asignadas INT NOT NULL DEFAULT 0,
            KEY idx_periodo (periodo_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* Lo que cobra cada proveedor. Las filas con tipo_id nulo son los cargos
       sueltos ("Consumo extra"), cada uno con su regla de reparto. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS licencias_ms_facturas (
            id INT AUTO_INCREMENT PRIMARY KEY,
            periodo_id INT NOT NULL,
            proveedor VARCHAR(120) NOT NULL,
            factura_numero VARCHAR(60) DEFAULT NULL,
            factura_fecha DATE DEFAULT NULL,
            tipo_id INT DEFAULT NULL,
            concepto VARCHAR(120) DEFAULT NULL,
            cantidad INT NOT NULL DEFAULT 0,
            valor_total DECIMAL(14,2) NOT NULL DEFAULT 0,
            reparto VARCHAR(12) NOT NULL DEFAULT 'prorrata',
            sucursal_fija VARCHAR(120) DEFAULT NULL,
            reparto_tipo_id INT DEFAULT NULL,
            KEY idx_periodo (periodo_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* EL CENTRO DE COSTO DE CADA PERSONA
       Esto no sale del tenant de Microsoft ni del maestro de usuarios: lo define
       Recursos Humanos y lo hacen llegar en una planilla. Se guarda por correo,
       que es la única llave que comparten la planilla de RRHH, el export de
       Microsoft y el maestro de usuarios.

       Se guarda aparte de licencias_ms_correos a propósito: esa tabla es solo
       para los correos que el maestro no logra resolver, y el centro de costo
       lo tienen todos. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS licencias_ms_centros (
            upn VARCHAR(190) NOT NULL PRIMARY KEY,
            centro_costo VARCHAR(120) NOT NULL,
            nombre_planilla VARCHAR(220) DEFAULT NULL,
            origen VARCHAR(60) NOT NULL DEFAULT 'planilla_rrhh',
            actualizado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_centro (centro_costo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    sembrarCatalogoLicenciasMs($pdo);
}

/* Deja cargado el catálogo con lo que ya se vio en los exportes reales.
   Solo inserta lo que falta: nunca pisa lo que se haya corregido a mano. */
function sembrarCatalogoLicenciasMs(PDO $pdo): void {
    $tipos = [
        ['Licencia Office',                    1, 10],
        ['Licencia Office sin Teams',          1, 20],
        ['Exchange Online',                    1, 30],
        ['Power BI Premium',                   1, 40],
        ['Power BI Pro',                       1, 50],
        ['Microsoft 365 E3',                   1, 60],
        ['Microsoft Fabric (Gratis)',          0, 90],
        ['Microsoft Power Automate Free',      0, 91],
        ['Microsoft Power Apps for Developer', 0, 92],
        ['Microsoft Teams Exploratory',        0, 93],
    ];
    $ins = $pdo->prepare("INSERT IGNORE INTO licencias_ms_tipos (nombre, facturable, orden) VALUES (?, ?, ?)");
    foreach ($tipos as $t) $ins->execute($t);

    $porNombre = [];
    foreach ($pdo->query("SELECT id, nombre FROM licencias_ms_tipos") as $f) {
        $porNombre[(string)$f['nombre']] = (int)$f['id'];
    }

    $alias = [
        /* Columna "Licenses" del CSV de usuarios. */
        ['Microsoft 365 Empresa Estándar',             'Licencia Office',           'tenant'],
        ['Microsoft 365 Empresa Estándar (sin Teams)', 'Licencia Office sin Teams', 'tenant'],
        ['Exchange Online (plan 1)',                   'Exchange Online',           'tenant'],
        ['Power BI Premium por usuario',               'Power BI Premium',          'tenant'],
        ['Power BI Pro',                               'Power BI Pro',              'tenant'],
        ['Microsoft 365 E3',                           'Microsoft 365 E3',          'tenant'],
        ['Microsoft Fabric (Gratis)',                  'Microsoft Fabric (Gratis)', 'tenant'],
        ['Microsoft Power Automate Free',              'Microsoft Power Automate Free', 'tenant'],
        ['Microsoft Power Apps for Developer',         'Microsoft Power Apps for Developer', 'tenant'],
        ['Microsoft Teams Exploratory',                'Microsoft Teams Exploratory', 'tenant'],
        /* Columna "Nombre del producto" del CSV de productos. */
        ['Microsoft 365 Business Standard',            'Licencia Office',           'producto'],
        ['Microsoft 365 Business Standard (no Teams)', 'Licencia Office sin Teams', 'producto'],
        ['Exchange Online (Plan 1)',                   'Exchange Online',           'producto'],
        ['Power BI Premium Per User',                  'Power BI Premium',          'producto'],
        /* Como los factura el proveedor. */
        ['Microsoft 365 Business Standard (NCE COM MTH)1 year', 'Licencia Office',           'proveedor'],
        ['Microsoft 365 Business Standard (NO TEAMS)1 year',    'Licencia Office sin Teams', 'proveedor'],
        ['Microsoft 365 E3 (NCE COM MTH)1 year',                'Microsoft 365 E3',          'proveedor'],
        ['Power BI Premium Per User (NCE COM MTH)1 year',       'Power BI Premium',          'proveedor'],
        ['Power BI Pro (NCE COM MTH)1 year',                    'Power BI Pro',              'proveedor'],
        ['Power BI Premium Per User',                           'Power BI Premium',          'proveedor'],
        ['Exchange Online (Plan 1)',                            'Exchange Online',           'proveedor'],
        ['Microsoft 365 E3 consumo',                            'Microsoft 365 E3',          'proveedor'],
    ];
    $insA = $pdo->prepare("INSERT IGNORE INTO licencias_ms_alias (alias, tipo_id, origen) VALUES (?, ?, ?)");
    foreach ($alias as [$texto, $tipo, $origen]) {
        if (!isset($porNombre[$tipo])) continue;
        $insA->execute([normalizarNombreLic($texto), $porNombre[$tipo], $origen]);
    }

    /* Los dos perfiles de facturación del tenant. El de Claro trae un GUID
       pegado que puede cambiar, así que se guarda solo el comienzo y el
       calce se hace por prefijo. */
    $insP = $pdo->prepare("INSERT IGNORE INTO licencias_ms_proveedores (perfil, proveedor, perfil_original) VALUES (?, ?, ?)");
    $insP->execute([normalizarNombreLic('Licencias On Line S.A'), 'Cloud SCP', 'Licencias On Line S.A']);
    $insP->execute([normalizarNombreLic('Partner center billing group'), 'Claro', 'Partner center billing group for commerce root …']);
}

/* ---------- Normalizar ----------
   Sin tildes ni mayúsculas y sin signos, solo para comparar nombres. */
function normalizarNombreLic($valor): string {
    $txt = mb_strtolower(trim((string)$valor), 'UTF-8');
    $txt = str_replace(
        ['á','é','í','ó','ú','ñ','ü','Á','É','Í','Ó','Ú','Ñ','Ü'],
        ['a','e','i','o','u','n','u','a','e','i','o','u','n','u'],
        $txt
    );
    $txt = preg_replace('/[^a-z0-9 ]+/u', ' ', $txt);
    return mb_substr(trim(preg_replace('/\s+/', ' ', $txt)), 0, 190, 'UTF-8');
}

/* Encabezado de CSV a una clave comparable. */
function normalizarHeaderLic($h): string {
    $h = mb_strtolower(trim((string)$h), 'UTF-8');
    $h = str_replace(['á','é','í','ó','ú','ñ','ü'], ['a','e','i','o','u','n','u'], $h);
    return preg_replace('/[^a-z0-9]+/u', '', $h);
}

/* Coma, punto y coma o tabulación: se elige la que más aparezca. */
function detectarSeparadorLic(string $linea): string {
    $c = [',' => substr_count($linea, ','), ';' => substr_count($linea, ';'), "\t" => substr_count($linea, "\t")];
    arsort($c);
    $sep = array_key_first($c);
    return ($c[$sep] ?? 0) > 0 ? $sep : ',';
}

/* "$ 1.214.008" o "1214008" -> 1214008.0 */
function montoLicenciasMs($valor): float {
    $limpio = preg_replace('/[^0-9]/', '', (string)$valor);
    return $limpio === '' ? 0.0 : (float)$limpio;
}

/* Los montos llegan de dos lados: escritos en pantalla con formato de plata
   ("$2.147.559") o leídos de la base ya como número ("2147559.00"). Hay que
   distinguirlos: quitarle los puntos a un decimal de la base lo multiplicaría
   por cien. */
function valorFacturaLicenciasMs($valor): float {
    if (is_int($valor) || is_float($valor)) return (float)$valor;
    $texto = trim((string)$valor);
    if ($texto === '') return 0.0;
    if (is_numeric($texto)) return (float)$texto;
    return montoLicenciasMs($texto);
}

/* ---------- Leer un CSV ----------
   El BOM se saca ANTES de parsear: si no, se pega al primer encabezado y
   queda como «"Nombre del producto"» con las comillas incluidas. */
function leerCsvLicenciasMs(string $ruta): array {
    $salida = ['ok' => false, 'error' => '', 'encabezados' => [], 'filas' => [], 'separador' => ','];

    $texto = @file_get_contents($ruta);
    if ($texto === false || $texto === '') { $salida['error'] = 'No se pudo leer el CSV o está vacío.'; return $salida; }
    $texto = preg_replace('/^\xEF\xBB\xBF/', '', $texto);

    $primeraLinea = strtok($texto, "\r\n");
    $sep = detectarSeparadorLic((string)$primeraLinea);
    $salida['separador'] = $sep;

    $fh = fopen('php://memory', 'r+');
    fwrite($fh, $texto);
    rewind($fh);

    /* El encabezado no siempre esta en la primera linea: la planilla que manda
       recursos humanos empieza con una fila vacia de puros separadores. Se
       salta lo que venga en blanco hasta encontrar algo escrito, porque una
       fila sin ningun titulo no sirve de encabezado para nada. */
    $cabecera = false;
    while (($posible = fgetcsv($fh, 0, $sep)) !== false) {
        if (!$posible) continue;
        foreach ($posible as $celda) {
            if (trim((string)$celda) !== '') { $cabecera = $posible; break 2; }
        }
    }
    if (!$cabecera) { fclose($fh); $salida['error'] = 'No se pudieron leer los encabezados.'; return $salida; }

    $usadas = [];
    $listaClaves = [];
    foreach ($cabecera as $i => $titulo) {
        $titulo = trim((string)$titulo);
        $clave = normalizarHeaderLic($titulo);
        if ($clave === '') $clave = 'col' . $i;
        while (isset($usadas[$clave])) $clave .= 'x';   // dos columnas iguales no se pisan
        $usadas[$clave] = true;
        $listaClaves[] = $clave;
        $salida['encabezados'][] = ['clave' => $clave, 'titulo' => $titulo];
    }

    while (($datos = fgetcsv($fh, 0, $sep)) !== false) {
        if (!$datos) continue;
        $vacia = true;
        foreach ($datos as $v) { if (trim((string)$v) !== '') { $vacia = false; break; } }
        if ($vacia) continue;

        $fila = [];
        foreach ($listaClaves as $i => $clave) $fila[$clave] = trim((string)($datos[$i] ?? ''));
        $salida['filas'][] = $fila;
    }
    fclose($fh);

    $salida['ok'] = true;
    return $salida;
}

/* ---------- Leer un Excel ----------
   Los proveedores mandan el detalle de la factura en .xlsx. Se lee con
   ZipArchive + SimpleXML, que ya vienen con PHP: nada de librerías nuevas.
   Devuelve lo mismo que leerCsvLicenciasMs para que el resto sea igual. */
function leerXlsxLicenciasMs(string $ruta): array {
    $salida = ['ok' => false, 'error' => '', 'encabezados' => [], 'filas' => []];

    if (!class_exists('ZipArchive')) { $salida['error'] = 'El servidor no puede abrir archivos Excel (falta ZipArchive).'; return $salida; }
    $z = new ZipArchive();
    if ($z->open($ruta) !== true) { $salida['error'] = 'No se pudo abrir el Excel.'; return $salida; }

    /* Los textos van en una tabla aparte y las celdas los referencian. */
    $compartidos = [];
    $ss = $z->getFromName('xl/sharedStrings.xml');
    if ($ss !== false && $ss !== '') {
        $xml = @simplexml_load_string($ss);
        if ($xml !== false) {
            foreach ($xml->si as $si) {
                $texto = isset($si->t) ? (string)$si->t : '';
                foreach ($si->r as $r) $texto .= (string)$r->t;
                $compartidos[] = $texto;
            }
        }
    }

    /* La primera hoja del libro. */
    $hoja = $z->getFromName('xl/worksheets/sheet1.xml');
    if ($hoja === false) {
        for ($i = 0; $i < $z->numFiles; $i++) {
            $nombre = $z->getNameIndex($i);
            if (strpos($nombre, 'xl/worksheets/') === 0 && substr($nombre, -4) === '.xml') {
                $hoja = $z->getFromName($nombre);
                break;
            }
        }
    }
    $z->close();
    if ($hoja === false || $hoja === '') { $salida['error'] = 'El Excel no trae hojas legibles.'; return $salida; }

    $xml = @simplexml_load_string($hoja);
    if ($xml === false) { $salida['error'] = 'No se pudo leer la hoja del Excel.'; return $salida; }

    $crudas = [];
    foreach ($xml->sheetData->row as $row) {
        $fila = [];
        foreach ($row->c as $c) {
            preg_match('/^([A-Z]+)/', (string)$c['r'], $m);
            $col = $m[1] ?? '';
            if ($col === '') continue;
            $tipo = (string)$c['t'];
            $valor = isset($c->v) ? (string)$c->v : '';
            if ($tipo === 's') $valor = $compartidos[(int)$valor] ?? '';
            elseif ($tipo === 'inlineStr') $valor = isset($c->is->t) ? (string)$c->is->t : '';
            $fila[$col] = trim($valor);
        }
        if ($fila) $crudas[] = $fila;
    }
    if (!$crudas) { $salida['error'] = 'El Excel está vacío.'; return $salida; }

    /* El encabezado es el primer renglón con al menos tres celdas escritas. */
    $iCabecera = 0;
    foreach ($crudas as $i => $fila) {
        $llenas = 0;
        foreach ($fila as $v) if ($v !== '') $llenas++;
        if ($llenas >= 3) { $iCabecera = $i; break; }
    }

    $usadas = [];
    $porColumna = [];
    foreach ($crudas[$iCabecera] as $col => $titulo) {
        $titulo = trim((string)$titulo);
        if ($titulo === '') continue;
        $clave = normalizarHeaderLic($titulo);
        if ($clave === '') $clave = 'col' . $col;
        while (isset($usadas[$clave])) $clave .= 'x';
        $usadas[$clave] = true;
        $porColumna[$col] = $clave;
        $salida['encabezados'][] = ['clave' => $clave, 'titulo' => $titulo, 'columna' => $col];
    }

    foreach (array_slice($crudas, $iCabecera + 1) as $fila) {
        $limpia = [];
        $vacia = true;
        foreach ($porColumna as $col => $clave) {
            $v = trim((string)($fila[$col] ?? ''));
            $limpia[$clave] = $v;
            if ($v !== '') $vacia = false;
        }
        if ($vacia) continue;
        $salida['filas'][] = $limpia;
    }

    $salida['ok'] = true;
    return $salida;
}

/* ---------- Leer una factura en PDF ----------
   Cloud SCP manda la factura electrónica en PDF, no en planilla. Se saca el
   texto con pdftotext —el mismo que ya usa Starlink— y se arma la misma
   estructura de filas que el lector de Excel, para que todo lo demás siga
   igual. */
function textoPdfLicenciasMs(string $ruta, string $modo = '-layout'): string {
    if (!function_exists('exec')) return '';
    $candidatos = [
        'pdftotext',
        'C:\\Program Files\\Git\\mingw64\\bin\\pdftotext.exe',
        'C:\\xampp\\pdftotext.exe',
    ];
    foreach ($candidatos as $bin) {
        if (strpos($bin, ':') !== false && !is_file($bin)) continue;
        $exe = (strpos($bin, ' ') !== false) ? '"' . $bin . '"' : $bin;
        $lineas = [];
        $codigo = 1;
        @exec($exe . ' ' . $modo . ' -enc UTF-8 ' . escapeshellarg($ruta) . ' - 2>&1', $lineas, $codigo);
        if ($codigo !== 0) continue;
        $texto = implode("\n", $lineas);
        return (trim($texto, " \t\n\r\0\x0B\x0C") !== '') ? $texto : '';
    }
    return '';
}

/* "17 de Julio del 2026" o "2026-07-17" -> "2026-07-17" */
function fechaFacturaLicenciasMs(string $texto): ?string {
    $meses = [
        'enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6,
        'julio' => 7, 'agosto' => 8, 'septiembre' => 9, 'setiembre' => 9,
        'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12,
    ];
    /* OJO: acá NO se puede usar normalizarNombreLic(), porque esa corta el texto
       a 190 letras —está hecha para nombres, no para documentos— y la fecha de
       la factura queda más allá. Se normaliza igual pero sin cortar. */
    $t = mb_strtolower(trim($texto), 'UTF-8');
    $t = str_replace(
        ['á','é','í','ó','ú','ñ','ü'],
        ['a','e','i','o','u','n','u'],
        $t
    );
    $t = preg_replace('/\s+/', ' ', $t);
    if (preg_match('/(\d{1,2}) de ([a-z]+) del? (\d{4})/', $t, $m) && isset($meses[$m[2]])) {
        return sprintf('%04d-%02d-%02d', (int)$m[3], $meses[$m[2]], (int)$m[1]);
    }
    if (preg_match('/(\d{4})-(\d{2})-(\d{2})/', $texto, $m)) return "{$m[1]}-{$m[2]}-{$m[3]}";
    if (preg_match('#(\d{1,2})[/-](\d{1,2})[/-](\d{4})#', $texto, $m)) {
        return sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
    }
    return null;
}

/* Las filas del detalle de una factura: descripción a la izquierda y números
   a la derecha. Se parte por columnas (dos o más espacios) en vez de adivinar
   con una expresión, porque las descripciones traen números ("Microsoft 365
   E3") y las columnas de descuento o impuesto adicional vienen vacías. */
function filasFacturaDesdeTextoLicenciasMs(string $texto, string $numero = '', string $fecha = ''): array {
    $filas = [];
    foreach (preg_split('/\r\n|\r|\n/', $texto) as $renglon) {
        $columnas = preg_split('/\s{2,}/', trim((string)$renglon));
        if (!$columnas || count($columnas) < 3) continue;

        $descripcion = '';
        $numeros = [];
        foreach ($columnas as $celda) {
            $celda = trim((string)$celda);
            if ($celda === '' || $celda === '-') continue;
            if (preg_match('/^\$?\s*[\d][\d.,]*$/u', $celda)) { $numeros[] = $celda; continue; }
            /* La primera celda con letras es el producto; lo que venga
               después son columnas que no interesan. */
            if ($descripcion === '' && preg_match('/\p{L}/u', $celda)) $descripcion = $celda;
        }
        if ($descripcion === '' || count($numeros) < 2) continue;

        $cantidad = (int)montoLicenciasMs($numeros[0]);
        $valor = montoLicenciasMs(end($numeros));
        if ($valor <= 0) continue;

        $filas[] = [
            'producto' => $descripcion,
            'cantidad' => (string)$cantidad,
            'monto' => (string)$valor,
            'factura' => $numero,
            'fecha' => $fecha,
        ];
    }
    return $filas;
}

/* El total que declara la factura, para comprobar que el detalle se leyó
   completo. Se devuelven los dos: el neto y el total con impuestos, porque
   según el proveedor las líneas del detalle vienen en una base o en la otra. */
function totalesDeclaradosFacturaLicenciasMs(string $texto): array {
    $plano = preg_replace('/[ \t]+/', ' ', $texto);
    $neto = 0.0;
    $total = 0.0;
    if (preg_match('/(?:MONTO|TOTAL)\s+NETO\s*:?\s*\$?\s*([0-9][\d.,]*)/iu', $plano, $m)) $neto = montoLicenciasMs($m[1]);
    elseif (preg_match('/\bNETO\b\s*:?\s*\$?\s*([0-9][\d.,]*)/iu', $plano, $m)) $neto = montoLicenciasMs($m[1]);
    if (preg_match_all('/\bTOTAL\b\s*:?\s*\$?\s*([0-9][\d.,]*)/iu', $plano, $todos) && !empty($todos[1])) {
        $total = montoLicenciasMs(end($todos[1]));
    }
    return ['neto' => $neto, 'total' => $total];
}

/*
   DE QUÉ PROVEEDOR ES ESTA FACTURA
   Se reconoce del propio documento, por el RUT o por el nombre del emisor. Sirve
   para que la pantalla lo deje elegido sola: antes había que tener cargado el
   CSV de productos para que el desplegable tuviera algo, y sin eso la factura no
   se podía colgar de ningún proveedor.

   Los RUT están puestos acá y no en la base porque son del emisor de la factura,
   no del perfil de facturación que trae el CSV de Microsoft.
*/
function proveedorDeFacturaLicenciasMs(string $texto): string {
    $plano = mb_strtolower(preg_replace('/\s+/', ' ', $texto), 'UTF-8');
    $soloNumeros = preg_replace('/[^0-9k]/i', '', $plano);

    $porRut = [
        '770138329' => 'Cloud SCP',      /* CLOUDCSP SOLUCIONES TECNOLOGICAS SPA */
    ];
    foreach ($porRut as $rut => $prov) {
        if (strpos($soloNumeros, $rut) !== false) return $prov;
    }

    $porNombre = [
        'cloudcsp' => 'Cloud SCP',
        'cloud csp' => 'Cloud SCP',
        'licencias on line' => 'Cloud SCP',
    ];
    foreach ($porNombre as $aguja => $prov) {
        if (strpos($plano, $aguja) !== false) return $prov;
    }

    /* "claro" va aparte y como palabra completa: si se buscara suelto, calzaría
       con cualquier "declaro" del texto legal de la factura. */
    if (preg_match('/\bclaro\b/u', $plano)) return 'Claro';

    return '';
}

/* Los proveedores que el sistema ya conoce, para poder elegirlos en la ventana
   de la factura. Salen de la tabla de perfiles y de lo que ya se ha facturado:
   asi no hay que escribir el nombre a mano y no aparecen dos "Claro" distintos
   por una mayuscula. */
function proveedoresConocidosLicenciasMs(PDO $pdo): array {
    $nombres = [];
    foreach (['SELECT DISTINCT proveedor FROM licencias_ms_proveedores',
              'SELECT DISTINCT proveedor FROM licencias_ms_facturas',
              'SELECT DISTINCT proveedor FROM licencias_ms_suscripciones'] as $sql) {
        try {
            foreach ($pdo->query($sql) as $fila) {
                $n = trim((string)$fila['proveedor']);
                if ($n !== '') $nombres[$n] = true;
            }
        } catch (Throwable $e) {
            /* La tabla puede no existir todavia: no es motivo para caerse. */
        }
    }
    $lista = array_keys($nombres);
    sort($lista, SORT_NATURAL | SORT_FLAG_CASE);
    return $lista;
}
function leerFacturaPdfLicenciasMs(string $ruta): array {
    $salida = ['ok' => false, 'error' => '', 'encabezados' => [], 'filas' => []];

    /* Cada factura sale bien con un modo distinto de pdftotext: la misma
       factura de Cloud SCP con "-layout" deja la columna Valor corrida una
       fila (a Microsoft 365 E3 no le llega ningún número) y con "-table" sale
       perfecta. Así que se prueban los tres y se elige el que CUADRE con el
       total que declara la propia factura, en vez de cargar lo primero que
       salga. */
    $mejor = null;
    foreach (['-table', '-layout', '-raw'] as $modo) {
        $texto = textoPdfLicenciasMs($ruta, $modo);
        if ($texto === '') continue;

        $numero = '';
        if (preg_match('/FACTURA\s+ELECTR[ÓO]NICA\s*N[°ºo]?\s*([0-9]{3,})/iu', $texto, $m)) $numero = $m[1];
        elseif (preg_match('/\bN[°ºo]\s*([0-9]{3,})\b/u', $texto, $m)) $numero = $m[1];

        /* Primero el rótulo "Fecha de Emisión" si lo trae; si no, se busca en todo
           el documento, porque las de Cloud SCP dicen "Santiago, 18 de Agosto de
           2026" sin ningún rótulo. */
        $fecha = null;
        if (preg_match('/Fecha\s+(?:de\s+)?Emisi[oó]n\s*:?\s*([^\r\n]+)/iu', $texto, $m)) {
            $fecha = fechaFacturaLicenciasMs($m[1]);
        }
        if ($fecha === null) $fecha = fechaFacturaLicenciasMs($texto);

        $filas = filasFacturaDesdeTextoLicenciasMs($texto, $numero, (string)$fecha);
        if (!$filas) continue;

        /* Algunos PDF traen la copia del documento y cada línea sale dos
           veces: se juntan las repetidas exactas si así el total cuadra. */
        $declarados = totalesDeclaradosFacturaLicenciasMs($texto);
        $variantes = [$filas];
        $unicas = [];
        foreach ($filas as $f) $unicas[$f['producto'] . '|' . $f['cantidad'] . '|' . $f['monto']] = $f;
        if (count($unicas) < count($filas)) $variantes[] = array_values($unicas);

        foreach ($variantes as $candidatas) {
            $suma = 0.0;
            foreach ($candidatas as $f) $suma += (float)$f['monto'];
            $cuadra = ($declarados['neto'] > 0 && abs($suma - $declarados['neto']) <= 2)
                   || ($declarados['total'] > 0 && abs($suma - $declarados['total']) <= 2);

            $intento = [
                'filas' => $candidatas, 'numero' => $numero, 'fecha' => $fecha, 'modo' => $modo,
                'suma' => $suma, 'declarados' => $declarados, 'cuadra' => $cuadra,
            ];
            if ($cuadra) { $mejor = $intento; break 2; }
            /* Sin calzar, se guarda el que más se acerque para poder avisar. */
            if ($mejor === null) $mejor = $intento;
        }
    }

    if ($mejor === null) {
        $salida['error'] = 'No se pudo leer el detalle del PDF. Puede ser un escaneo, o falta pdftotext en el servidor.';
        return $salida;
    }

    $salida['filas'] = $mejor['filas'];
    $numero = $mejor['numero'];
    $fecha = $mejor['fecha'];
    $salida['modo'] = $mejor['modo'];
    $salida['total_lineas'] = $mejor['suma'];
    $salida['total_declarado'] = $mejor['declarados']['neto'] > 0 ? $mejor['declarados']['neto'] : $mejor['declarados']['total'];
    $salida['cuadra'] = $mejor['cuadra'];

    if (!$salida['filas']) {
        $salida['error'] = 'No se reconoció el detalle de la factura en el PDF.';
        return $salida;
    }

    /* Se declaran los encabezados como si viniera de una planilla. */
    $salida['encabezados'] = [
        ['clave' => 'producto', 'titulo' => 'Descripcion'],
        ['clave' => 'cantidad', 'titulo' => 'Cantidad'],
        ['clave' => 'monto',    'titulo' => 'Valor $'],
        ['clave' => 'factura',  'titulo' => 'Factura'],
        ['clave' => 'fecha',    'titulo' => 'Fecha'],
    ];
    $salida['ok'] = true;
    $salida['factura_numero'] = $numero;
    $salida['factura_fecha'] = $fecha;
    /* De quién es la factura, sacado del propio documento. */
    $salida['proveedor'] = proveedorDeFacturaLicenciasMs(textoPdfLicenciasMs($ruta, $mejor['modo']));
    return $salida;
}

/* Lee CSV, Excel o PDF según la extensión. */
function leerPlanillaLicenciasMs(string $ruta, string $nombreOriginal = ''): array {
    $ext = strtolower(pathinfo($nombreOriginal !== '' ? $nombreOriginal : $ruta, PATHINFO_EXTENSION));
    if ($ext === 'pdf') return leerFacturaPdfLicenciasMs($ruta);
    return in_array($ext, ['xlsx', 'xlsm'], true)
        ? leerXlsxLicenciasMs($ruta)
        : leerCsvLicenciasMs($ruta);
}

/* Qué columna es cada cosa en el CSV de usuarios. Primero lo configurado el
   mes pasado; si no, se adivina por el nombre del encabezado. */
function columnasCsvLicenciasMs(PDO $pdo, array $encabezados): array {
    $pistas = [
        'usuario'   => ['userprincipalname', 'upn', 'correo', 'email', 'mail', 'signinname', 'nombredeusuario'],
        'nombre'    => ['displayname', 'nombreparamostrar', 'nombre'],
        'licencias' => ['licenses', 'licencias', 'licenciasasignadas', 'productosconlicencia', 'license'],
        'oficina'   => ['office', 'oficina', 'sucursal', 'city', 'ciudad'],
        'area'      => ['department', 'departamento', 'area', 'division'],
    ];

    $guardado = [];
    try {
        foreach ($pdo->query("SELECT clave, valor FROM licencias_ms_config WHERE clave LIKE 'col_%'") as $f) {
            $guardado[substr((string)$f['clave'], 4)] = (string)$f['valor'];
        }
    } catch (Throwable $e) {
        // Primera vez: no hay nada guardado.
    }

    $disponibles = [];
    foreach ($encabezados as $e) $disponibles[$e['clave']] = true;

    $elegidas = [];
    foreach ($pistas as $campo => $palabras) {
        if (isset($guardado[$campo]) && isset($disponibles[$guardado[$campo]])) {
            $elegidas[$campo] = $guardado[$campo];
            continue;
        }
        $elegidas[$campo] = '';
        foreach ($palabras as $palabra) {                       // calce exacto
            if (isset($disponibles[$palabra])) { $elegidas[$campo] = $palabra; break; }
        }
        if ($elegidas[$campo] === '') {                          // que lo contenga
            foreach ($palabras as $palabra) {
                foreach ($encabezados as $e) {
                    if (strpos($e['clave'], $palabra) !== false) { $elegidas[$campo] = $e['clave']; break 2; }
                }
            }
        }
    }
    return $elegidas;
}

function guardarColumnasLicenciasMs(PDO $pdo, array $columnas): void {
    $st = $pdo->prepare("INSERT INTO licencias_ms_config (clave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)");
    foreach (['usuario', 'nombre', 'licencias', 'oficina', 'area'] as $campo) {
        $valor = trim((string)($columnas[$campo] ?? ''));
        if ($valor === '') continue;
        $st->execute(['col_' . $campo, mb_substr($valor, 0, 190, 'UTF-8')]);
    }
}

/* ---------- Sucursal de cada usuario ----------
   Sale del maestro de usuarios, cruzando por correo. Se unifican las
   variantes de escritura ("Sala de ventas" y "Sala de Ventas" son la misma)
   quedándose con la forma que más usuarios tienen. */
function sucursalDeCorreoLicenciasMs(PDO $pdo): array {
    $conteo = [];
    $filas = [];
    foreach ($pdo->query("SELECT correo, sucursal FROM usuarios WHERE correo IS NOT NULL AND correo <> ''") as $u) {
        $correo = mb_strtolower(trim((string)$u['correo']), 'UTF-8');
        $sucursal = trim((string)$u['sucursal']);
        if ($correo === '' || $sucursal === '') continue;
        $filas[$correo] = $sucursal;
        $conteo[normalizarNombreLic($sucursal)][$sucursal] = ($conteo[normalizarNombreLic($sucursal)][$sucursal] ?? 0) + 1;
    }

    $canonica = [];
    foreach ($conteo as $clave => $formas) {
        arsort($formas);
        $canonica[$clave] = (string)array_key_first($formas);
    }

    $mapa = [];
    foreach ($filas as $correo => $sucursal) {
        $mapa[$correo] = $canonica[normalizarNombreLic($sucursal)] ?? $sucursal;
    }

    /* Lo dicho a mano en meses anteriores completa lo que el maestro no tiene. */
    try {
        foreach ($pdo->query("SELECT upn, sucursal FROM licencias_ms_correos") as $c) {
            $correo = mb_strtolower(trim((string)$c['upn']), 'UTF-8');
            if ($correo === '' || isset($mapa[$correo])) continue;
            $mapa[$correo] = trim((string)$c['sucursal']);
        }
    } catch (Throwable $e) {
        // Primera vez: la tabla se crea al asegurar el esquema.
    }
    return $mapa;
}

/*
   EL CENTRO DE COSTO POR CORREO
   Devuelve el mapa correo => centro de costo con lo que trajo RRHH. Los correos
   quedan en minúsculas y sin espacios, porque en las planillas vienen escritos
   de todas las formas.
*/
function centroDeCorreoLicenciasMs(PDO $pdo): array {
    $mapa = [];
    try {
        foreach ($pdo->query("SELECT upn, centro_costo FROM licencias_ms_centros") as $c) {
            $correo = mb_strtolower(trim((string)$c['upn']), 'UTF-8');
            $cc = trim((string)$c['centro_costo']);
            if ($correo === '' || $cc === '') continue;
            $mapa[$correo] = $cc;
        }
    } catch (Throwable $e) {
        /* Primera vez: la tabla se crea al asegurar el esquema. */
    }
    return $mapa;
}

/*
   GUARDA LOS CENTROS DE COSTO QUE MANDÓ RRHH

   $filas es una lista de ['correo' => ..., 'centro_costo' => ..., 'nombre' => ...].
   Lo que ya estaba con el mismo centro no se toca; lo que cambió se actualiza y
   se cuenta aparte, para poder mostrar en pantalla a quién le cambió el área.

   Un centro en blanco NO borra el que había: si la planilla viene con la celda
   vacía es porque nadie la llenó, no porque la persona dejó de tener centro.
*/
function guardarCentrosLicenciasMs(PDO $pdo, array $filas, string $origen = 'planilla_rrhh'): array {
    asegurarTablasLicenciasMs($pdo);

    $antes = centroDeCorreoLicenciasMs($pdo);
    $nuevos = 0;
    $cambiados = [];
    $iguales = 0;
    $sinCentro = 0;

    $st = $pdo->prepare("
        INSERT INTO licencias_ms_centros (upn, centro_costo, nombre_planilla, origen)
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            centro_costo = VALUES(centro_costo),
            nombre_planilla = VALUES(nombre_planilla),
            origen = VALUES(origen),
            actualizado_en = CURRENT_TIMESTAMP
    ");

    foreach ($filas as $fila) {
        $correo = mb_strtolower(trim((string)($fila['correo'] ?? '')), 'UTF-8');
        $cc = trim((string)($fila['centro_costo'] ?? ''));
        $nombre = trim((string)($fila['nombre'] ?? ''));
        if ($correo === '' || strpos($correo, '@') === false) continue;
        if ($cc === '') { $sinCentro++; continue; }

        $tenia = $antes[$correo] ?? null;
        if ($tenia === null) $nuevos++;
        elseif (normalizarNombreLic($tenia) !== normalizarNombreLic($cc)) {
            $cambiados[] = ['correo' => $correo, 'antes' => $tenia, 'ahora' => $cc];
        } else {
            $iguales++;
        }

        $st->execute([$correo, $cc, $nombre !== '' ? $nombre : null, $origen]);
    }

    return [
        'nuevos' => $nuevos,
        'cambiados' => $cambiados,
        'iguales' => $iguales,
        'sin_centro' => $sinCentro,
        'total_guardados' => $nuevos + count($cambiados) + $iguales,
    ];
}

/*
   EL CENTRO DE COSTO PUESTO A MANO

   Va a la misma tabla que la planilla, pero con origen "a_mano" para poder
   distinguirlo. Eso importa: si despues llega una planilla de RRHH con otro
   centro para el mismo correo, la planilla manda —RRHH es quien define los
   centros—. Lo de a mano tapa el hueco mientras tanto.

   Dejar el centro en blanco aca SI borra el que habia, al reves que la
   planilla: en una planilla la celda vacia suele ser un descuido, aca es
   alguien borrandolo a proposito.
*/
function guardarCentrosAManoLicenciasMs(PDO $pdo, array $filas): array {
    asegurarTablasLicenciasMs($pdo);
    $antes = centroDeCorreoLicenciasMs($pdo);

    $puestos = 0;
    $borrados = 0;
    $iguales = 0;

    $st = $pdo->prepare("
        INSERT INTO licencias_ms_centros (upn, centro_costo, nombre_planilla, origen)
        VALUES (?, ?, ?, 'a_mano')
        ON DUPLICATE KEY UPDATE
            centro_costo = VALUES(centro_costo),
            nombre_planilla = VALUES(nombre_planilla),
            origen = 'a_mano',
            actualizado_en = CURRENT_TIMESTAMP
    ");
    $stBorrar = $pdo->prepare("DELETE FROM licencias_ms_centros WHERE upn = ?");

    foreach ($filas as $fila) {
        $correo = mb_strtolower(trim((string)($fila['correo'] ?? '')), 'UTF-8');
        if ($correo === '' || strpos($correo, '@') === false) continue;
        $cc     = trim((string)($fila['centro_costo'] ?? ''));
        $nombre = trim((string)($fila['nombre'] ?? ''));
        $tenia  = $antes[$correo] ?? '';

        if ($cc === '') {
            if ($tenia !== '') { $stBorrar->execute([$correo]); $borrados++; }
            continue;
        }
        if ($tenia !== '' && normalizarNombreLic($tenia) === normalizarNombreLic($cc)) { $iguales++; continue; }
        $st->execute([$correo, $cc, $nombre !== '' ? $nombre : null]);
        $puestos++;
    }

    return ['puestos' => $puestos, 'borrados' => $borrados, 'iguales' => $iguales];
}

/* Los centros de costo que ya se conocen, para ofrecerlos en pantalla. */
function centrosConocidosLicenciasMs(PDO $pdo): array {
    $out = [];
    try {
        foreach ($pdo->query("SELECT centro_costo, COUNT(*) n FROM licencias_ms_centros GROUP BY centro_costo ORDER BY centro_costo") as $c) {
            $out[trim((string)$c['centro_costo'])] = (int)$c['n'];
        }
    } catch (Throwable $e) {
    }
    return $out;
}

/* Deja anotada la sucursal de los correos que no están en el maestro, para
   que el mes siguiente salgan resueltos solos. */
function recordarCorreosLicenciasMs(PDO $pdo, array $lineas): int {
    /* Solo cuentan los que el maestro resuelve DE VERDAD: estar en usuarios
       con la sucursal en blanco no sirve, y esos también hay que recordarlos. */
    $delMaestro = [];
    foreach ($pdo->query("SELECT correo FROM usuarios WHERE correo IS NOT NULL AND correo <> '' AND sucursal IS NOT NULL AND TRIM(sucursal) <> ''") as $u) {
        $delMaestro[mb_strtolower(trim((string)$u['correo']), 'UTF-8')] = true;
    }

    $porRecordar = [];
    foreach ($lineas as $l) {
        $upn = mb_strtolower(trim((string)($l['upn'] ?? '')), 'UTF-8');
        $sucursal = trim((string)($l['sucursal'] ?? ''));
        if ($upn === '' || $sucursal === '' || isset($delMaestro[$upn])) continue;
        $porRecordar[$upn] = $sucursal;
    }
    if (!$porRecordar) return 0;

    $st = $pdo->prepare("INSERT INTO licencias_ms_correos (upn, sucursal) VALUES (?, ?) ON DUPLICATE KEY UPDATE sucursal = VALUES(sucursal)");
    foreach ($porRecordar as $upn => $sucursal) {
        $st->execute([mb_substr($upn, 0, 190, 'UTF-8'), mb_substr($sucursal, 0, 120, 'UTF-8')]);
    }
    return count($porRecordar);
}

/* ---------- Área de cada usuario ----------
   Sale del maestro de usuarios (usuarios.area), y si ahí no está, de la
   columna "Department" del CSV del tenant. Los dos lados no siempre dicen lo
   mismo, así que cuál manda se define con la fila `area_desde` en config:
   'maestro' (por defecto) o 'csv'. Se unifican las variantes de escritura
   (Logística / Logistica / Ligistica son la misma). */
function areaDeCorreoLicenciasMs(PDO $pdo): array {
    $conteo = [];
    $filas = [];
    foreach ($pdo->query("SELECT correo, area FROM usuarios WHERE correo IS NOT NULL AND correo <> ''") as $u) {
        $correo = mb_strtolower(trim((string)$u['correo']), 'UTF-8');
        $area = trim((string)$u['area']);
        if ($correo === '' || $area === '') continue;
        $filas[$correo] = $area;
        $conteo[normalizarNombreLic($area)][$area] = ($conteo[normalizarNombreLic($area)][$area] ?? 0) + 1;
    }
    $canonica = [];
    foreach ($conteo as $clave => $formas) {
        arsort($formas);
        $canonica[$clave] = (string)array_key_first($formas);
    }
    $mapa = [];
    foreach ($filas as $correo => $area) {
        $mapa[$correo] = $canonica[normalizarNombreLic($area)] ?? $area;
    }
    return $mapa;
}

/* Qué fuente manda para el área. */
function areaDesdeLicenciasMs(PDO $pdo): string {
    try {
        $st = $pdo->prepare("SELECT valor FROM licencias_ms_config WHERE clave = ? LIMIT 1");
        $st->execute(['area_desde']);
        $v = $st->fetchColumn();
        if ($v !== false && trim((string)$v) === 'csv') return 'csv';
    } catch (Throwable $e) {
        // Sin config: manda el maestro.
    }
    return 'maestro';
}

/*
   ¿DE DÓNDE SALE LA SUCURSAL: DEL CSV O DEL MAESTRO?
   Por omisión manda el CSV del tenant (su columna Office), porque es lo que está
   al día: si alguien se cambia de sucursal, en el tenant se ve y en el maestro a
   veces no. El maestro queda de respaldo para los que el CSV trae en blanco.

   Para invertirlo, la fila sucursal_desde = maestro en licencias_ms_config.
*/
function sucursalDesdeLicenciasMs(PDO $pdo): string {
    try {
        $st = $pdo->prepare("SELECT valor FROM licencias_ms_config WHERE clave = ? LIMIT 1");
        $st->execute(['sucursal_desde']);
        $v = $st->fetchColumn();
        if ($v !== false && trim((string)$v) === 'maestro') return 'maestro';
    } catch (Throwable $e) {
        // Sin config: manda el CSV.
    }
    return 'csv';
}

/*
   LA SUCURSAL DEL CSV, ESCRITA COMO LA ESCRIBE EL MAESTRO
   El tenant dice "CD Valle Grande" y el maestro "Valle Grande"; si no se juntan,
   la misma sucursal sale dos veces en el desglose. Se compara sin tildes ni
   mayúsculas, y si el nombre del CSV contiene el del maestro (o al revés) se usa
   el del maestro, que es el que ve la gente en el resto del sistema.
*/
function sucursalCanonicaLicenciasMs(string $delCsv, array $conocidas): string {
    $delCsv = trim($delCsv);
    if ($delCsv === '') return '';

    $clave = normalizarNombreLic($delCsv);
    if ($clave === '') return $delCsv;

    /* Calza igual. */
    foreach ($conocidas as $c) {
        if (normalizarNombreLic($c) === $clave) return $c;
    }

    /* Uno contiene al otro: se toma la conocida más larga que calce, para que
       "Valle Grande" no le gane a "CD Valle Grande" si las dos existieran. */
    $mejor = '';
    $largo = 0;
    foreach ($conocidas as $c) {
        $ck = normalizarNombreLic($c);
        if ($ck === '' || strlen($ck) <= $largo) continue;
        if (strpos($clave, $ck) !== false || strpos($ck, $clave) !== false) {
            $mejor = $c;
            $largo = strlen($ck);
        }
    }
    /* Si no se parece a ninguna conocida, se respeta lo que dice el CSV. */
    return $mejor !== '' ? $mejor : $delCsv;
}

/* Sucursales que ya se usan, para las sugerencias. */
function sucursalesConocidasLicenciasMs(PDO $pdo): array {
    $lista = array_values(array_unique(array_values(sucursalDeCorreoLicenciasMs($pdo))));
    usort($lista, function ($a, $b) { return strcasecmp($a, $b); });
    return $lista;
}

/* ---------- Catálogo ---------- */
function catalogoLicenciasMs(PDO $pdo): array {
    asegurarTablasLicenciasMs($pdo);
    $tipos = [];
    foreach ($pdo->query("SELECT id, nombre, facturable, orden FROM licencias_ms_tipos ORDER BY orden ASC, nombre ASC") as $t) {
        $tipos[(int)$t['id']] = [
            'id' => (int)$t['id'],
            'nombre' => (string)$t['nombre'],
            'facturable' => (int)$t['facturable'] === 1,
            'orden' => (int)$t['orden'],
        ];
    }
    $alias = [];
    foreach ($pdo->query("SELECT alias, tipo_id FROM licencias_ms_alias") as $a) {
        $alias[(string)$a['alias']] = (int)$a['tipo_id'];
    }
    $proveedores = [];
    foreach ($pdo->query("SELECT perfil, proveedor FROM licencias_ms_proveedores") as $p) {
        $proveedores[(string)$p['perfil']] = (string)$p['proveedor'];
    }
    return ['tipos' => $tipos, 'alias' => $alias, 'proveedores' => $proveedores];
}

function tipoDeAliasLicenciasMs(array $catalogo, string $nombre): ?int {
    $clave = normalizarNombreLic($nombre);
    if ($clave === '') return null;

    /* Lo normal: el nombre calza tal cual con un alias conocido. */
    if (isset($catalogo['alias'][$clave])) return $catalogo['alias'][$clave];

    /*
       Las facturas no escriben el producto igual que el tenant: le agregan cosas
       ("Microsoft 365 E3 - Licencias Contrato Anual - Pago Mensual") o el PDF lo
       corta. Así que si no calza exacto se busca el alias más LARGO que sea el
       comienzo del nombre, y si tampoco, el más largo que aparezca dentro.

       El más largo y no el primero, porque "microsoft 365 business standard" es
       el comienzo de "microsoft 365 business standard no teams": si ganara el
       corto, las licencias sin Teams se irían al tipo equivocado.
    */
    $mejor = null;
    $largo = 0;
    foreach ($catalogo['alias'] as $alias => $tipoId) {
        $alias = (string)$alias;
        if ($alias === '' || strlen($alias) <= $largo) continue;
        if (strpos($clave, $alias) === 0) { $mejor = $tipoId; $largo = strlen($alias); }
    }
    if ($mejor !== null) return $mejor;

    foreach ($catalogo['alias'] as $alias => $tipoId) {
        $alias = (string)$alias;
        /* Menos de 8 letras no se busca por dentro: "office" o "e3" calzarían
           con cualquier cosa. */
        if (strlen($alias) < 8 || strlen($alias) <= $largo) continue;
        if (strpos($clave, $alias) !== false) { $mejor = $tipoId; $largo = strlen($alias); }
    }
    return $mejor;
}

/* El tenant nombra al proveedor con su perfil de facturación, que en el caso
   de Claro es "Partner center billing group for commerce root <GUID>". Como
   ese GUID puede cambiar, si no calza exacto se prueba por prefijo. */
function proveedorDePerfilLicenciasMs(array $catalogo, string $perfil): string {
    $clave = normalizarNombreLic($perfil);
    if ($clave === '') return '';
    if (isset($catalogo['proveedores'][$clave])) return $catalogo['proveedores'][$clave];
    foreach ($catalogo['proveedores'] as $guardado => $nombre) {
        if (mb_strlen($guardado, 'UTF-8') >= 12 && strpos($clave, $guardado) === 0) return $nombre;
    }
    return '';
}

/* ---------- CSV de usuarios -> filas resueltas ---------- */
function resolverLicenciasMs(PDO $pdo, array $filasCsv, array $columnas): array {
    $catalogo = catalogoLicenciasMs($pdo);
    $porCorreo = sucursalDeCorreoLicenciasMs($pdo);
    $areaPorCorreo = areaDeCorreoLicenciasMs($pdo);
    $areaManda = areaDesdeLicenciasMs($pdo);
    $sucursalManda = sucursalDesdeLicenciasMs($pdo);
    $sucursalesConocidas = array_values(array_unique(array_values($porCorreo)));

    $colUsuario   = (string)($columnas['usuario'] ?? '');
    $colNombre    = (string)($columnas['nombre'] ?? '');
    $colLicencias = (string)($columnas['licencias'] ?? '');
    $colOficina   = (string)($columnas['oficina'] ?? '');
    $colArea      = (string)($columnas['area'] ?? '');

    $resueltas = [];
    $sinTipo = [];
    $sinSucursal = [];
    $sinArea = [];

    foreach ($filasCsv as $fila) {
        $upn     = $colUsuario   !== '' ? trim((string)($fila[$colUsuario] ?? '')) : '';
        $nombre  = $colNombre    !== '' ? trim((string)($fila[$colNombre] ?? '')) : '';
        $oficina = $colOficina   !== '' ? trim((string)($fila[$colOficina] ?? '')) : '';
        $crudo   = $colLicencias !== '' ? trim((string)($fila[$colLicencias] ?? '')) : '';

        /* "Unlicensed" son los buzones y salas sin licencia: no interesan. */
        if ($crudo === '' || strcasecmp($crudo, 'Unlicensed') === 0) continue;

        /* El área: la del maestro o la del CSV, según lo configurado; la
           otra queda de respaldo cuando la primera viene vacía. */
        $areaCsv = $colArea !== '' ? trim((string)($fila[$colArea] ?? '')) : '';
        $areaMaestro = $areaPorCorreo[mb_strtolower($upn, 'UTF-8')] ?? '';
        $area = ($areaManda === 'csv')
            ? ($areaCsv !== '' ? $areaCsv : $areaMaestro)
            : ($areaMaestro !== '' ? $areaMaestro : $areaCsv);
        if ($area === '' && $upn !== '' && !isset($sinArea[$upn])) {
            $sinArea[$upn] = ['upn' => $upn, 'nombre' => $nombre];
        }

        /* La sucursal: la del CSV o la del maestro, según lo configurado; la otra
           queda de respaldo cuando la primera viene en blanco. Igual que el área. */
        $sucursalMaestro = $porCorreo[mb_strtolower($upn, 'UTF-8')] ?? '';
        $sucursalCsv = sucursalCanonicaLicenciasMs($oficina, $sucursalesConocidas);
        $sucursal = ($sucursalManda === 'csv')
            ? ($sucursalCsv !== '' ? $sucursalCsv : $sucursalMaestro)
            : ($sucursalMaestro !== '' ? $sucursalMaestro : $sucursalCsv);
        if ($sucursal === '' && $upn !== '' && !isset($sinSucursal[$upn])) {
            $sinSucursal[$upn] = ['upn' => $upn, 'nombre' => $nombre, 'office_csv' => $oficina, 'licencias' => $crudo];
        }

        /* El tenant junta las licencias de un usuario con "+". */
        foreach (preg_split('/\s*\+\s*/', $crudo) as $licencia) {
            $licencia = trim((string)$licencia);
            if ($licencia === '') continue;
            $tipoId = tipoDeAliasLicenciasMs($catalogo, $licencia);
            if ($tipoId === null) {
                $clave = normalizarNombreLic($licencia);
                if (!isset($sinTipo[$clave])) $sinTipo[$clave] = ['licencia' => $licencia, 'usuarios' => 0];
                $sinTipo[$clave]['usuarios']++;
            }
            $resueltas[] = [
                'upn' => $upn,
                'display_name' => $nombre,
                'office_csv' => $oficina,
                'licencia_cruda' => $licencia,
                'tipo_id' => $tipoId,
                'sucursal' => $sucursal,
                'area' => $area,
                'area_csv' => $areaCsv,
                'area_maestro' => $areaMaestro,
            ];
        }
    }

    return [
        'lineas' => $resueltas,
        'sin_tipo' => array_values($sinTipo),
        'sin_sucursal' => array_values($sinSucursal),
        'sin_area' => array_values($sinArea),
        'catalogo' => $catalogo,
    ];
}

/* ---------- CSV de productos -> quién vende qué ----------
   "Licencias asignadas" viene repetida en todas las filas del mismo producto
   (es el total del tenant); lo que distingue a cada suscripción es
   "Cantidad comprada". */
/* ---------- La planilla de centros de costo ----------
   La que manda recursos humanos. Sus encabezados cambian de un mes a otro
   ("CC", "Centro de costo", "Correo", "Usuario"), asi que se buscan por
   aproximacion y el correo tambien por su forma: la columna donde los valores
   tienen arroba. */
function filasCentrosLicenciasMs(array $lectura): array {
    $claves = array_column($lectura['encabezados'] ?? [], 'clave');
    $buscar = function (array $agujas) use ($claves) {
        foreach ($agujas as $a) foreach ($claves as $c) if ($c === $a) return $c;
        foreach ($agujas as $a) foreach ($claves as $c) if (strpos($c, $a) !== false) return $c;
        return '';
    };
    $colCorreo = $buscar(['correo', 'mail', 'upn', 'userprincipalname']);
    $colCentro = $buscar(['cc', 'centrodecosto', 'centro']);
    $colNombre = $buscar(['usuario', 'nombre', 'displayname']);

    /* Si el encabezado no dijo cual es el correo, se busca la columna cuyos
       valores tengan arroba. */
    if ($colCorreo === '') {
        foreach ($claves as $c) {
            $conArroba = 0;
            foreach ($lectura['filas'] as $fila) {
                if (strpos((string)($fila[$c] ?? ''), '@') !== false) $conArroba++;
            }
            if ($conArroba > 0 && $conArroba >= count($lectura['filas']) / 2) { $colCorreo = $c; break; }
        }
    }
    if ($colCorreo === '' || $colCentro === '') return [];

    $filas = [];
    foreach ($lectura['filas'] as $fila) {
        $correo = trim((string)($fila[$colCorreo] ?? ''));
        $centro = trim((string)($fila[$colCentro] ?? ''));
        if ($correo === '' || strpos($correo, '@') === false || $centro === '') continue;
        $filas[] = [
            'correo' => $correo,
            'centro_costo' => $centro,
            'nombre' => $colNombre !== '' ? trim((string)($fila[$colNombre] ?? '')) : '',
        ];
    }
    return $filas;
}

/* ---------- Que es este archivo ----------
   Devuelve una de estas palabras:

     usuarios  el export de usuarios del tenant (quien tiene cada licencia)
     productos el export de productos (cuantas compro cada proveedor)
     factura   el documento del proveedor, sea el PDF o el Excel del detalle
     centros   la planilla de recursos humanos con el centro de costo
     export    una planilla que genero este mismo sistema: no se vuelve a subir
     ''        no se reconoce

   Se mira lo que trae dentro y no el nombre, porque los nombres cambian todos
   los meses. El orden importa: se prueba primero lo que tiene una marca unica.
*/
function queArchivoEsLicenciasMs(array $lectura, string $extension = ''): string {
    if (strtolower($extension) === 'pdf') return 'factura';

    $claves = [];
    $titulos = [];
    foreach (($lectura['encabezados'] ?? []) as $e) {
        $claves[] = (string)$e['clave'];
        $titulos[] = (string)$e['titulo'];
    }
    $tiene = function (string $aguja) use ($claves) {
        foreach ($claves as $c) if (strpos($c, $aguja) !== false) return true;
        return false;
    };

    /* Lo que genera este sistema arranca con su propio titulo en la celda A1. */
    if (preg_match('/^licencias\s+microsoft\s+\d{4}-\d{2}/i', trim((string)($titulos[0] ?? '')))) {
        return 'export';
    }

    /* El export de usuarios es el unico que trae el UPN. */
    if ($tiene('userprincipalname') || ($tiene('displayname') && $tiene('licenses'))) return 'usuarios';

    /* El de productos: por el encabezado, o por la forma cuando llega sin el
       (18 columnas y "Organizativo" en la segunda). */
    if ($tiene('nombredelproducto') || $tiene('cantidadcomprada')) return 'productos';
    if (count($titulos) === 18 && normalizarHeaderLic((string)($titulos[1] ?? '')) === 'organizativo') return 'productos';

    /* El detalle de la factura del proveedor: una columna de monto en pesos
       —el encabezado trae el signo $— junto a una de producto o familia. */
    $hayMonto = false;
    foreach ($titulos as $tit) if (strpos($tit, '$') !== false) { $hayMonto = true; break; }
    if ($hayMonto && ($tiene('producto') || $tiene('familia') || $tiene('descripcion'))) return 'factura';

    /* La planilla de recursos humanos: correo y centro de costo. */
    if (($tiene('correo') || $tiene('usuario')) && ($tiene('cc') || $tiene('centrodecosto') || $tiene('centro'))) {
        return 'centros';
    }

    return '';
}

/* ---------- El export de productos que llega sin encabezados ----------
   Bajado del portal de Microsoft trae su fila de titulos, pero si alguien lo
   abre y lo vuelve a guardar puede perderla: el de agosto empezaba directo en
   "Power BI Pro;Organizativo;15;...". Ahi el lector toma esa suscripcion como
   encabezado, se pierde una y las demas quedan con columnas sin nombre.

   Se reconoce por la forma, no por el nombre del archivo: 18 columnas y la
   segunda dice "Organizativo", que es el tipo de cuenta y viene igual en
   todas las filas. Las columnas del export estan siempre en el mismo orden,
   asi que se nombran por posicion y la fila que se habia tomado de encabezado
   vuelve a ser un dato. */
function enderezarProductosLicenciasMs(array $filas, array $encabezados): array {
    $claves = array_column($encabezados, 'clave');
    $titulos = array_column($encabezados, 'titulo');

    /* Si el encabezado tiene la columna del producto, el archivo esta bien. */
    foreach ($claves as $c) {
        if (strpos($c, 'nombredelproducto') === 0) return $filas;
    }
    if (count($titulos) !== 18) return $filas;
    if (normalizarHeaderLic((string)($titulos[1] ?? '')) !== 'organizativo') return $filas;

    $porPosicion = [
        0  => 'nombredelproductoincluyenombrespersonalizados',
        1  => 'tipodecuenta',
        2  => 'licenciasasignadas',
        3  => 'licenciasdisponibles',
        6  => 'perfildefacturacion',
        14 => 'cantidadcomprada',
    ];
    $renombrar = function (array $valoresEnOrden) use ($porPosicion) {
        $fila = [];
        foreach ($porPosicion as $i => $nombre) $fila[$nombre] = trim((string)($valoresEnOrden[$i] ?? ''));
        return $fila;
    };

    /* Solo las filas de datos: todas dicen "Organizativo" en la segunda
       columna. Asi se recupera la que se habia tomado de encabezado y, si el
       archivo trae la fila de titulos suelta mas abajo —el de agosto la tenia
       al final—, esa se deja fuera en vez de colarse como una suscripcion
       vacia. */
    $esDato = function (array $enOrden) {
        return normalizarHeaderLic((string)($enOrden[1] ?? '')) === 'organizativo';
    };

    $salida = [];
    if ($esDato($titulos)) $salida[] = $renombrar($titulos);
    foreach ($filas as $fila) {
        $enOrden = [];
        foreach ($claves as $i => $clave) $enOrden[$i] = $fila[$clave] ?? '';
        if (!$esDato($enOrden)) continue;
        $salida[] = $renombrar($enOrden);
    }
    return $salida;
}

function resolverProductosLicenciasMs(PDO $pdo, array $filasCsv, array $encabezados = []): array {
    $catalogo = catalogoLicenciasMs($pdo);
    if ($encabezados) $filasCsv = enderezarProductosLicenciasMs($filasCsv, $encabezados);

    $claveProducto = 'nombredelproductoincluyenombrespersonalizados';
    $suscripciones = [];
    $sinTipo = [];
    $perfiles = [];

    foreach ($filasCsv as $fila) {
        /* El encabezado del producto es larguísimo: se busca por si cambia. */
        $producto = trim((string)($fila[$claveProducto] ?? ''));
        if ($producto === '') {
            foreach ($fila as $clave => $valor) {
                if (strpos($clave, 'nombredelproducto') === 0) { $producto = trim((string)$valor); break; }
            }
        }
        if ($producto === '') continue;

        $perfil = trim((string)($fila['perfildefacturacion'] ?? ''));
        $compradas = (int)montoLicenciasMs($fila['cantidadcomprada'] ?? 0);
        /* En el Excel viene como "254, de 3 suscripciones activas", y Microsoft le
           pone marcas invisibles de dirección de texto alrededor del número: vale el
           primer número que aparezca. Juntando todos los dígitos quedaba 2543. */
        $txtAsignadas = (string)($fila['licenciasasignadas'] ?? '');
        $asignadas = preg_match('/(\d[\d\.]*)/u', $txtAsignadas, $mAsig) ? (int)str_replace('.', '', $mAsig[1]) : 0;

        $tipoId = tipoDeAliasLicenciasMs($catalogo, $producto);
        if ($tipoId === null) {
            $clave = normalizarNombreLic($producto);
            if (!isset($sinTipo[$clave])) $sinTipo[$clave] = ['licencia' => $producto, 'usuarios' => 0];
            $sinTipo[$clave]['usuarios'] += $compradas;
        }

        $proveedor = proveedorDePerfilLicenciasMs($catalogo, $perfil);
        if ($perfil !== '') $perfiles[normalizarNombreLic($perfil)] = ['perfil' => $perfil, 'proveedor' => $proveedor];

        $suscripciones[] = [
            'tipo_id' => $tipoId,
            'producto_crudo' => $producto,
            'perfil' => $perfil,
            'proveedor' => $proveedor,
            'compradas' => $compradas,
            'asignadas' => $asignadas,
        ];
    }

    return [
        'suscripciones' => $suscripciones,
        'sin_tipo' => array_values($sinTipo),
        'perfiles' => array_values($perfiles),
    ];
}

/* ---------- Detalle de la factura del proveedor ----------
   Claro manda un Excel con una fila por servicio cobrado: familia, N° de
   factura, producto y monto. De ahí solo interesan las filas cuyo producto
   sea una licencia conocida; el resto (enlaces, internet, horas de
   ingeniería) se devuelve aparte para que quede a la vista lo que se dejó
   fuera, en vez de desaparecer sin aviso. */
function resolverFacturaProveedorLicenciasMs(PDO $pdo, array $filas, array $encabezados, string $proveedor = ''): array {
    $catalogo = catalogoLicenciasMs($pdo);

    /* Qué columna es cada cosa. El monto en pesos es el encabezado que trae
       el signo $ ("UF $40.120,2"); la otra columna de monto viene en UF. */
    $col = ['producto' => '', 'factura' => '', 'monto' => '', 'moneda' => '', 'familia' => '', 'cantidad' => ''];
    foreach ($encabezados as $e) {
        $clave = $e['clave'];
        $titulo = $e['titulo'];
        if ($col['producto'] === '' && (strpos($clave, 'producto') !== false || strpos($clave, 'descripcion') !== false || strpos($clave, 'servicio') !== false)) $col['producto'] = $clave;
        if ($col['factura'] === ''  && strpos($clave, 'factura') !== false) $col['factura'] = $clave;
        if ($col['moneda'] === ''   && strpos($clave, 'moneda') !== false)  $col['moneda'] = $clave;
        if ($col['familia'] === ''  && strpos($clave, 'familia') !== false) $col['familia'] = $clave;
        if ($col['cantidad'] === '' && (strpos($clave, 'cantidad') !== false || $clave === 'cant')) $col['cantidad'] = $clave;
        if ($col['monto'] === '' && strpos($titulo, '$') !== false) $col['monto'] = $clave;
    }
    /* Si ninguna columna trae "$", se busca por nombre. */
    if ($col['monto'] === '') {
        foreach ($encabezados as $e) {
            if (preg_match('/^(monto|total|valor|importe|neto)/', $e['clave'])) { $col['monto'] = $e['clave']; break; }
        }
    }

    $lineas = [];
    $ignoradas = [];
    $facturas = [];
    foreach ($filas as $fila) {
        $producto = $col['producto'] !== '' ? trim((string)($fila[$col['producto']] ?? '')) : '';
        $monto = $col['monto'] !== '' ? valorFacturaLicenciasMs($fila[$col['monto']] ?? 0) : 0.0;
        if ($producto === '' && $monto <= 0) continue;

        $tipoId = $producto !== '' ? tipoDeAliasLicenciasMs($catalogo, $producto) : null;
        $numero = $col['factura'] !== '' ? trim((string)($fila[$col['factura']] ?? '')) : '';
        $familia = $col['familia'] !== '' ? trim((string)($fila[$col['familia']] ?? '')) : '';

        if ($tipoId === null || empty($catalogo['tipos'][$tipoId]['facturable'])) {
            /* La fila del total no es un servicio: no vale la pena mostrarla. */
            if ($producto === '') continue;
            $ignoradas[] = ['producto' => $producto, 'familia' => $familia, 'monto' => $monto, 'factura_numero' => $numero];
            continue;
        }

        $clave = $tipoId . '|' . $numero;
        if (!isset($lineas[$clave])) {
            $lineas[$clave] = [
                'proveedor' => $proveedor,
                'tipo_id' => $tipoId,
                'tipo' => $catalogo['tipos'][$tipoId]['nombre'],
                'producto_crudo' => $producto,
                'factura_numero' => $numero,
                'cantidad' => 0,
                'valor_total' => 0.0,
            ];
        }
        $primeraDelTipo = ($lineas[$clave]['valor_total'] <= 0 && $lineas[$clave]['cantidad'] === 0);
        $lineas[$clave]['valor_total'] += $monto;
        /* Si el mismo tipo aparece dos veces en la misma factura, la segunda es
           un recargo (el "Microsoft 365 E3 consumo" de Cloud SCP): se le suma
           la plata pero NO las unidades, que ya venían en la primera. */
        if ($col['cantidad'] !== '' && $primeraDelTipo) {
            $lineas[$clave]['cantidad'] = (int)valorFacturaLicenciasMs($fila[$col['cantidad']] ?? 0);
        } elseif (!$primeraDelTipo) {
            $lineas[$clave]['recargos'] = ($lineas[$clave]['recargos'] ?? 0) + $monto;
        }
        if ($numero !== '') $facturas[$numero] = ($facturas[$numero] ?? 0) + $monto;
    }

    return [
        'lineas' => array_values($lineas),
        'ignoradas' => $ignoradas,
        'facturas' => $facturas,
        'columnas' => $col,
    ];
}

/* ---------- La matriz sucursal x tipo ----------
   Es la tabla de arriba de la planilla: solo cantidades. */
function matrizLicenciasMs(array $lineas, array $catalogo): array {
    $tipos = [];
    foreach ($catalogo['tipos'] as $t) if ($t['facturable']) $tipos[$t['id']] = $t['nombre'];

    $matriz = [];
    $totales = [];
    foreach ($lineas as $l) {
        $tipoId = $l['tipo_id'] ?? null;
        if ($tipoId === null || !isset($tipos[$tipoId])) continue;   // gratis o sin resolver
        $sucursal = trim((string)($l['sucursal'] ?? ''));
        if ($sucursal === '') $sucursal = 'Sin sucursal';
        $matriz[$sucursal][$tipoId] = ($matriz[$sucursal][$tipoId] ?? 0) + 1;
        $totales[$tipoId] = ($totales[$tipoId] ?? 0) + 1;
    }

    uksort($matriz, function ($a, $b) {
        $aSin = $a === 'Sin sucursal' ? 1 : 0;
        $bSin = $b === 'Sin sucursal' ? 1 : 0;
        if ($aSin !== $bSin) return $aSin - $bSin;
        return strcasecmp($a, $b);
    });

    return ['tipos' => $tipos, 'filas' => $matriz, 'totales' => $totales];
}

/* ---------- Repartir un monto sin perder ni inventar pesos ----------
   Se calculan las partes exactas, se truncan, y los pesos que sobran se
   entregan a los que quedaron con mayor resto. La suma da siempre el total.
   Así se evita la deriva de multiplicar por un unitario ya redondeado, que
   es lo que deja el Excel en 2.147.570 cuando la factura dice 2.147.559. */
function repartirMontoLicenciasMs(float $total, array $pesos): array {
    $suma = 0.0;
    foreach ($pesos as $p) $suma += (float)$p;
    $objetivo = (int)round($total);
    if ($suma <= 0 || $objetivo === 0) {
        return array_map(function () { return 0; }, $pesos);
    }

    $base = [];
    $restos = [];
    $asignado = 0;
    foreach ($pesos as $clave => $peso) {
        $exacto = $objetivo * ((float)$peso / $suma);
        $entero = (int)floor($exacto);
        $base[$clave] = $entero;
        $restos[$clave] = $exacto - $entero;
        $asignado += $entero;
    }

    $sobran = $objetivo - $asignado;
    if ($sobran > 0) {
        arsort($restos);
        foreach (array_keys($restos) as $clave) {
            if ($sobran <= 0) break;
            $base[$clave]++;
            $sobran--;
        }
    }
    return $base;
}

/* ---------- El reparto ----------
   Una fila por sucursal y tipo de licencia, con su cantidad, su valor
   unitario y su plata. El proveedor se informa a nivel de tipo, que es
   hasta donde llega el dato del tenant. */
function repartirLicenciasMs(array $lineas, array $facturas, array $suscripciones, array $catalogo, bool $promediarMixtos = true): array {
    /* Cuántas licencias de cada tipo tiene cada sucursal. */
    $conteo = [];
    foreach ($lineas as $l) {
        $tipoId = $l['tipo_id'] ?? null;
        if ($tipoId === null) continue;
        $tipo = $catalogo['tipos'][(int)$tipoId] ?? null;
        if (!$tipo || !$tipo['facturable']) continue;
        $sucursal = trim((string)($l['sucursal'] ?? ''));
        if ($sucursal === '') $sucursal = 'Sin sucursal';
        $conteo[(int)$tipoId][$sucursal] = ($conteo[(int)$tipoId][$sucursal] ?? 0) + 1;
    }

    /* Qué proveedores ponen cada tipo, según el CSV de productos. */
    $proveedoresPorTipo = [];
    foreach ($suscripciones as $s) {
        $tipoId = $s['tipo_id'] ?? null;
        if ($tipoId === null) continue;
        $prov = trim((string)($s['proveedor'] ?? '')) ?: trim((string)($s['perfil'] ?? ''));
        if ($prov === '') continue;
        $proveedoresPorTipo[(int)$tipoId][$prov] = ($proveedoresPorTipo[(int)$tipoId][$prov] ?? 0) + (int)$s['compradas'];
    }

    /* Lo facturado, guardando cada línea por separado: los dos proveedores no
       cobran lo mismo por la misma licencia y la planilla tiene que mostrar el
       precio de cada factura, no un número que no aparece en ninguna. */
    $lineasPorTipo = [];
    $porProveedor = [];
    $sueltos = [];
    foreach ($facturas as $f) {
        $tipoId = (isset($f['tipo_id']) && $f['tipo_id'] !== null && $f['tipo_id'] !== '') ? (int)$f['tipo_id'] : null;
        if ($tipoId === null) { $sueltos[] = $f; continue; }
        $valorLinea = valorFacturaLicenciasMs($f['valor_total'] ?? 0);
        $proveedor = trim((string)($f['proveedor'] ?? '')) ?: 'Sin proveedor';
        $cantLinea = (int)($f['cantidad'] ?? 0);

        /* Dos líneas del mismo proveedor y tipo se suman. */
        if (!isset($lineasPorTipo[$tipoId][$proveedor])) {
            $lineasPorTipo[$tipoId][$proveedor] = [
                'proveedor' => $proveedor, 'monto' => 0.0, 'cantidad' => 0,
                'factura_numero' => (string)($f['factura_numero'] ?? ''),
                'factura_fecha' => (string)($f['factura_fecha'] ?? ''),
            ];
        }
        $lineasPorTipo[$tipoId][$proveedor]['monto'] += $valorLinea;
        $lineasPorTipo[$tipoId][$proveedor]['cantidad'] += $cantLinea;

        $porProveedor[] = [
            'proveedor' => $proveedor,
            'tipo_id' => $tipoId,
            'tipo' => $catalogo['tipos'][$tipoId]['nombre'] ?? ('Tipo ' . $tipoId),
            'factura_numero' => (string)($f['factura_numero'] ?? ''),
            'factura_fecha' => (string)($f['factura_fecha'] ?? ''),
            'cantidad' => $cantLinea,
            'valor_total' => $valorLinea,
            'valor_unitario' => $cantLinea > 0 ? ($valorLinea / $cantLinea) : 0.0,
        ];
    }

    $detalle = [];
    $descalces = [];
    /* Tipos que venden los dos proveedores: en esos, a qué proveedor pertenece
       cada licencia es un reparto, no un dato. Se anota para poder decirlo. */
    $mixtos = [];

    foreach ($lineasPorTipo as $tipoId => $lineasProv) {
        $nombreTipo = $catalogo['tipos'][$tipoId]['nombre'] ?? ('Tipo ' . $tipoId);
        $porSucursal = $conteo[$tipoId] ?? [];
        $asignadas = array_sum($porSucursal);
        /* Cuantas facturo el proveedor. Si su linea no trae cantidad —el detalle
           de Claro son montos y nada mas— se usan las que dice el CSV de productos
           que le compro. Sin esto el descalce mentia: decia "facturadas 0, en uso
           254" cuando la factura de Claro cubria las 254. Es el mismo criterio con
           el que se reparte la plata mas abajo, para que la tabla y el reparto no
           cuenten distinto. */
        $facturadas = 0;
        foreach ($lineasProv as $provCant => $lCant) {
            $facturadas += $lCant['cantidad'] > 0
                ? (int)$lCant['cantidad']
                : (int)($proveedoresPorTipo[$tipoId][$provCant] ?? 0);
        }
        if ($facturadas !== $asignadas) {
            $descalces[] = ['tipo' => $nombreTipo, 'facturadas' => $facturadas, 'asignadas' => $asignadas];
        }
        if (!$porSucursal) continue;   // se factura pero nadie la usa: queda en el descalce

        /* Cuántas unidades pone cada proveedor. Entran TODOS los que aparecen
           en el CSV de productos, tengan factura cargada o no: si falta el
           detalle de uno, sus licencias no pueden caerle al otro y hacerle
           subir el costo. Las de quien no facturó quedan sin plata y salen
           avisadas en los descalces. */
        $bolsa = [];
        foreach ($lineasProv as $prov => $l) {
            $bolsa[$prov] = $l['cantidad'] > 0
                ? (int)$l['cantidad']
                : (int)($proveedoresPorTipo[$tipoId][$prov] ?? 0);
        }
        foreach (($proveedoresPorTipo[$tipoId] ?? []) as $prov => $compradas) {
            if (!isset($bolsa[$prov])) $bolsa[$prov] = (int)$compradas;
        }
        foreach ($bolsa as $prov => $v) if ($v <= 0) unset($bolsa[$prov]);
        if (!$bolsa) {
            foreach ($lineasProv as $prov => $l) $bolsa[$prov] = 1;   // reparto parejo
        }

        /* Cuál usuario está en cuál suscripción no lo sabe ni Microsoft —junta
           las licencias en una sola bolsa por producto—, así que las de cada
           sucursal se reparten entre los proveedores en la misma proporción en
           que se compraron: todas las sucursales quedan con la misma mezcla,
           en vez de que la más grande se lleve una bolsa entera.

           Después se corrige para que el total de cada proveedor calce EXACTO
           con lo que factura. Por eso el valor unitario de cada fila es el de
           su factura y no un promedio. */
        $objetivo = (count($bolsa) === 1)
            ? [array_key_first($bolsa) => (int)$asignadas]
            : repartirMontoLicenciasMs((float)$asignadas, $bolsa);

        $unidadesSucProv = [];
        $asignadoProv = [];
        foreach ($porSucursal as $sucursal => $cantidad) {
            $reparto = (count($bolsa) === 1)
                ? [array_key_first($bolsa) => (int)$cantidad]
                : repartirMontoLicenciasMs((float)$cantidad, $bolsa);
            foreach ($reparto as $prov => $unidades) {
                $unidadesSucProv[$sucursal][$prov] = (int)$unidades;
                $asignadoProv[$prov] = ($asignadoProv[$prov] ?? 0) + (int)$unidades;
            }
        }

        /* El redondeo por sucursal deja a algún proveedor con una unidad de
           más y a otro con una de menos: se mueven entre sucursales hasta que
           cada uno tenga las suyas. */
        if (count($bolsa) > 1) {
            $sinFactura = [];
            foreach ($bolsa as $prov => $uds) {
                if (!isset($lineasProv[$prov])) $sinFactura[] = $prov;
            }
            $mixtos[$tipoId] = [
                'tipo' => $nombreTipo,
                'proveedores' => $bolsa,
                'total' => (int)array_sum($bolsa),
                'promediado' => $promediarMixtos,
                'sin_factura' => $sinFactura,
            ];
        }

        /* Cuando las venden los dos proveedores, la regla acordada es juntar
           todas las licencias del tipo y que cada una cueste lo mismo: se suma
           lo que cobran ambos y se divide por las CONTRATADAS. Es el costo
           medio ponderado, y evita tener que decidir —sin ningún dato que lo
           respalde— cuál sucursal usa la licencia de cuál proveedor.

           Se divide por las contratadas y no por las que están en uso, porque
           los proveedores facturan la suscripción completa: con 16 Power BI Pro
           contratadas y 15 en uso, dividir por 15 le carga a esas 15 personas
           el costo de la que sobra y hace desaparecer el desperdicio. Lo que no
           se usa va a su propia fila, igual que en el camino de un solo
           proveedor. */
        if ($promediarMixtos && count($bolsa) > 1) {
            $montoTipo = 0.0;
            $numeros = [];
            $fecha = '';
            foreach ($lineasProv as $prov => $l) {
                $montoTipo += (float)$l['monto'];
                if (trim((string)$l['factura_numero']) !== '') $numeros[trim((string)$l['factura_numero'])] = true;
                if ($fecha === '') $fecha = (string)$l['factura_fecha'];
            }
            $contratadas = (int)array_sum($bolsa);
            $unitario = $contratadas > 0 ? ($montoTipo / $contratadas) : 0.0;
            /* Nunca mas de 1: si se usan mas licencias de las facturadas —pasa
               cuando falta la factura de un proveedor— no se puede repartir mas
               plata de la que dicen los documentos. */
            $montoUsado = $contratadas > 0
                ? $montoTipo * min(1.0, $asignadas / $contratadas)
                : $montoTipo;
            $etiqueta = implode(' + ', array_keys($bolsa));

            $puesto = 0.0;
            foreach (repartirMontoLicenciasMs($montoUsado, $porSucursal) as $sucursal => $valor) {
                $unidades = (int)$porSucursal[$sucursal];
                if ($unidades <= 0 && $valor <= 0) continue;
                $puesto += (float)$valor;
                $detalle[] = [
                    'sucursal' => $sucursal,
                    'tipo_id' => $tipoId,
                    'tipo' => $nombreTipo,
                    'proveedor' => $etiqueta,
                    'factura_numero' => implode(' / ', array_keys($numeros)),
                    'factura_fecha' => $fecha,
                    'cantidad' => $unidades,
                    'valor_unitario' => $unitario,
                    'valor_total' => (float)$valor,
                    'proveedor_repartido' => true,
                ];
            }

            /* Lo que se paga por las que nadie usa, a la vista. */
            $sobranteTipo = $montoTipo - $puesto;
            if (round($sobranteTipo) > 0) {
                foreach (repartirMontoLicenciasMs($sobranteTipo, $porSucursal) as $sucursal => $valor) {
                    if ($valor <= 0) continue;
                    $detalle[] = [
                        'sucursal' => $sucursal,
                        'tipo_id' => $tipoId,
                        'tipo' => $nombreTipo . ' · pagadas sin asignar',
                        'proveedor' => '',
                        'factura_numero' => '',
                        'factura_fecha' => '',
                        'cantidad' => 0,
                        'valor_unitario' => 0.0,
                        'valor_total' => (float)$valor,
                    ];
                }
            }
            continue;
        }

        $vueltas = 0;
        while ($vueltas++ < 200) {
            $sobra = ''; $falta = '';
            foreach ($objetivo as $prov => $meta) {
                if (($asignadoProv[$prov] ?? 0) > $meta && $sobra === '') $sobra = $prov;
                if (($asignadoProv[$prov] ?? 0) < $meta && $falta === '') $falta = $prov;
            }
            if ($sobra === '' || $falta === '') break;

            $movido = false;
            foreach ($unidadesSucProv as $sucursal => $porProv) {
                if (($porProv[$sobra] ?? 0) <= 0) continue;
                $unidadesSucProv[$sucursal][$sobra]--;
                $unidadesSucProv[$sucursal][$falta] = ($porProv[$falta] ?? 0) + 1;
                $asignadoProv[$sobra]--;
                $asignadoProv[$falta] = ($asignadoProv[$falta] ?? 0) + 1;
                $movido = true;
                break;
            }
            if (!$movido) break;
        }

        /* Cada factura se reparte según las unidades que le tocaron, así el
           unitario que se muestra es el que dice la factura. */
        $sobrante = 0.0;
        foreach ($lineasProv as $prov => $l) {
            $usadas = (int)($asignadoProv[$prov] ?? 0);
            $delProveedor = max(1, (int)$bolsa[$prov]);
            if ($usadas <= 0) { $sobrante += (float)$l['monto']; continue; }

            /* Lo que corresponde a las unidades efectivamente en uso. El resto
               son licencias pagadas y sin asignar: se muestran aparte.

               OJO CON EL TOPE: la razon no puede pasar de 1. Si de un tipo hay
               mas licencias en uso que las que factura este proveedor —pasa
               cuando falta la factura del otro— sin el tope se cobraria mas de
               lo que dice el documento. Una factura de $615.360 por 20 E3 con
               30 en uso salia como $923.040. Las que quedan sin plata aparecen
               en los descalces, que es lo que hay que mirar. */
            $proporcion = min(1.0, $usadas / $delProveedor);
            $montoUsado = (float)$l['monto'] * $proporcion;
            $pesos = [];
            foreach ($unidadesSucProv as $sucursal => $porProv) {
                if (!empty($porProv[$prov])) $pesos[$sucursal] = (int)$porProv[$prov];
            }
            $repartido = repartirMontoLicenciasMs($montoUsado, $pesos);
            $sobrante += (float)$l['monto'] - array_sum($repartido);

            foreach ($pesos as $sucursal => $unidades) {
                $valor = (float)($repartido[$sucursal] ?? 0);
                $detalle[] = [
                    'sucursal' => $sucursal,
                    'tipo_id' => $tipoId,
                    'tipo' => $nombreTipo,
                    'proveedor' => $prov,
                    'factura_numero' => $l['factura_numero'],
                    'factura_fecha' => $l['factura_fecha'],
                    'cantidad' => (int)$unidades,
                    'valor_unitario' => $unidades > 0 ? ($valor / $unidades) : 0.0,
                    'valor_total' => $valor,
                    'proveedor_repartido' => isset($mixtos[$tipoId]),
                ];
            }
        }

        /* Lo que se paga por licencias que nadie está usando no se puede
           esconder: se reparte a prorrata pero en su propia fila, para que se
           vea cuánto cuesta tenerlas de más. */
        if (round($sobrante) > 0) {
            foreach (repartirMontoLicenciasMs($sobrante, $porSucursal) as $sucursal => $valor) {
                if ($valor <= 0) continue;
                $detalle[] = [
                    'sucursal' => $sucursal,
                    'tipo_id' => $tipoId,
                    'tipo' => $nombreTipo . ' · pagadas sin asignar',
                    'proveedor' => '',
                    'factura_numero' => '',
                    'factura_fecha' => '',
                    'cantidad' => 0,
                    'valor_unitario' => 0.0,
                    'valor_total' => (float)$valor,
                ];
            }
        }
    }

    /* Licencias que se están usando y de las que no se cargó ninguna factura
       —típico cuando todavía falta el detalle de un proveedor—. Sin esto
       desaparecerían de la planilla como si no existieran. */
    foreach ($conteo as $tipoId => $porSucursal) {
        if (isset($lineasPorTipo[$tipoId])) continue;
        $descalces[] = [
            'tipo' => $catalogo['tipos'][$tipoId]['nombre'] ?? ('Tipo ' . $tipoId),
            'facturadas' => 0,
            'asignadas' => (int)array_sum($porSucursal),
        ];
    }

    /* Cargos sueltos: a prorrata de lo ya asignado, entre las sucursales que
       usan un tipo de licencia, a una sucursal fija, o aparte sin repartir. */
    foreach ($sueltos as $f) {
        $monto = valorFacturaLicenciasMs($f['valor_total'] ?? 0);
        $reparto = (string)($f['reparto'] ?? 'prorrata');
        $concepto = trim((string)($f['concepto'] ?? '')) ?: 'Cargo adicional';
        $proveedor = trim((string)($f['proveedor'] ?? ''));
        if ($reparto === 'aparte' || $monto <= 0) continue;

        /* Cargos que pertenecen a un tipo, como el "Microsoft 365 E3 consumo"
           de Cloud SCP: se reparten solo entre quienes tienen esa licencia,
           no entre todas las sucursales. */
        if ($reparto === 'tipo') {
            $tipoDestino = (int)($f['reparto_tipo_id'] ?? 0);
            $pesosTipo = $conteo[$tipoDestino] ?? [];
            if ($pesosTipo) {
                $nombreDestino = $catalogo['tipos'][$tipoDestino]['nombre'] ?? '';
                foreach (repartirMontoLicenciasMs($monto, $pesosTipo) as $sucursal => $valor) {
                    if ($valor <= 0) continue;
                    $detalle[] = [
                        'sucursal' => $sucursal, 'tipo_id' => null,
                        'tipo' => $nombreDestino !== '' ? ($nombreDestino . ' · ' . $concepto) : $concepto,
                        'proveedor' => $proveedor,
                        'factura_numero' => (string)($f['factura_numero'] ?? ''),
                        'factura_fecha' => (string)($f['factura_fecha'] ?? ''),
                        'cantidad' => 0, 'valor_unitario' => 0.0, 'valor_total' => (float)$valor,
                    ];
                }
                continue;
            }
            /* Si nadie usa ese tipo, se cae al reparto general. */
            $reparto = 'prorrata';
        }

        if ($reparto === 'sucursal') {
            $detalle[] = [
                'sucursal' => trim((string)($f['sucursal_fija'] ?? '')) ?: 'Sin sucursal',
                'tipo_id' => null, 'tipo' => $concepto, 'proveedor' => $proveedor,
                'factura_numero' => (string)($f['factura_numero'] ?? ''), 'factura_fecha' => (string)($f['factura_fecha'] ?? ''),
                'cantidad' => 0, 'valor_unitario' => 0.0, 'valor_total' => $monto,
            ];
            continue;
        }

        $pesos = [];
        foreach ($detalle as $d) {
            if ($d['tipo_id'] === null) continue;
            $pesos[$d['sucursal']] = ($pesos[$d['sucursal']] ?? 0) + $d['valor_total'];
        }
        if (!$pesos) continue;
        foreach (repartirMontoLicenciasMs($monto, $pesos) as $sucursal => $valor) {
            if ($valor <= 0) continue;
            $detalle[] = [
                'sucursal' => $sucursal, 'tipo_id' => null, 'tipo' => $concepto, 'proveedor' => $proveedor,
                'factura_numero' => (string)($f['factura_numero'] ?? ''), 'factura_fecha' => (string)($f['factura_fecha'] ?? ''),
                'cantidad' => 0, 'valor_unitario' => 0.0, 'valor_total' => (float)$valor,
            ];
        }
    }

    usort($detalle, function ($a, $b) {
        $aSin = $a['sucursal'] === 'Sin sucursal' ? 1 : 0;
        $bSin = $b['sucursal'] === 'Sin sucursal' ? 1 : 0;
        if ($aSin !== $bSin) return $aSin - $bSin;
        $c = strcasecmp($a['sucursal'], $b['sucursal']);
        if ($c !== 0) return $c;
        $c = strcasecmp($a['tipo'], $b['tipo']);
        if ($c !== 0) return $c;
        return strcasecmp((string)($a['proveedor'] ?? ''), (string)($b['proveedor'] ?? ''));
    });

    $totalAsignado = 0.0;
    foreach ($detalle as $d) $totalAsignado += $d['valor_total'];
    $totalFacturado = 0.0;
    foreach ($facturas as $f) {
        $esSuelto = !isset($f['tipo_id']) || $f['tipo_id'] === null || $f['tipo_id'] === '';
        if ($esSuelto && (string)($f['reparto'] ?? 'prorrata') === 'aparte') continue;
        $totalFacturado += valorFacturaLicenciasMs($f['valor_total'] ?? 0);
    }

    usort($porProveedor, function ($a, $b) {
        $c = strcasecmp($a['proveedor'], $b['proveedor']);
        return $c !== 0 ? $c : strcasecmp($a['tipo'], $b['tipo']);
    });

    return [
        'detalle' => $detalle,
        'por_proveedor' => $porProveedor,
        'descalces' => $descalces,
        'mixtos' => array_values($mixtos),
        'total_asignado' => $totalAsignado,
        'total_facturado' => $totalFacturado,
        'cuadra' => abs($totalAsignado - $totalFacturado) <= LICMS_TOLERANCIA,
    ];
}

/* ---------- Quién tiene cada licencia ----------
   Una fila por usuario y licencia, con lo que le corresponde de la factura.
   El costo de cada grupo (sucursal + tipo) se reparte entre sus usuarios con
   el mismo criterio de siempre, así la suma por usuario da exactamente lo que
   dice la fila de esa sucursal. */
function detallePorUsuarioLicenciasMs(array $lineas, array $reparto, array $catalogo, array $centros = []): array {
    /* Plata de cada sucursal y tipo, juntando proveedores si vinieran
       separados. Los cargos sin tipo no se reparten por usuario. */
    $montoGrupo = [];
    foreach ($reparto['detalle'] as $d) {
        if (($d['tipo_id'] ?? null) === null) continue;
        $clave = $d['sucursal'] . '|' . $d['tipo_id'];
        $montoGrupo[$clave] = ($montoGrupo[$clave] ?? 0) + (float)$d['valor_total'];
    }

    /* Los usuarios de cada grupo. */
    $usuariosGrupo = [];
    foreach ($lineas as $l) {
        $tipoId = $l['tipo_id'] ?? null;
        if ($tipoId === null) continue;
        $tipo = $catalogo['tipos'][(int)$tipoId] ?? null;
        if (!$tipo || !$tipo['facturable']) continue;
        $sucursal = trim((string)($l['sucursal'] ?? '')) ?: 'Sin sucursal';
        $usuariosGrupo[$sucursal . '|' . (int)$tipoId][] = [
            'upn' => trim((string)($l['upn'] ?? '')),
            'nombre' => trim((string)($l['display_name'] ?? '')),
            'sucursal' => $sucursal,
            'tipo_id' => (int)$tipoId,
            'tipo' => $tipo['nombre'],
            'area' => trim((string)($l['area'] ?? '')) ?: 'Sin área',
            'area_csv' => trim((string)($l['area_csv'] ?? '')),
            'area_maestro' => trim((string)($l['area_maestro'] ?? '')),
            /* El centro de costo lo define Recursos Humanos y no sale del tenant:
               viene de licencias_ms_centros, cruzado por el correo. */
            'centro_costo' => $centros[mb_strtolower(trim((string)($l['upn'] ?? '')), 'UTF-8')] ?? '',
        ];
    }

    $salida = [];
    foreach ($usuariosGrupo as $clave => $usuarios) {
        $monto = (float)($montoGrupo[$clave] ?? 0);
        $pesos = [];
        foreach ($usuarios as $i => $u) $pesos[$i] = 1;   // todos pagan lo mismo
        $repartido = $monto > 0 ? repartirMontoLicenciasMs($monto, $pesos) : [];
        foreach ($usuarios as $i => $u) {
            $u['valor'] = (float)($repartido[$i] ?? 0);
            $salida[] = $u;
        }
    }

    usort($salida, function ($a, $b) {
        $aSin = $a['sucursal'] === 'Sin sucursal' ? 1 : 0;
        $bSin = $b['sucursal'] === 'Sin sucursal' ? 1 : 0;
        if ($aSin !== $bSin) return $aSin - $bSin;
        $c = strcasecmp($a['sucursal'], $b['sucursal']);
        if ($c !== 0) return $c;
        $c = strcasecmp($a['nombre'] !== '' ? $a['nombre'] : $a['upn'], $b['nombre'] !== '' ? $b['nombre'] : $b['upn']);
        if ($c !== 0) return $c;
        return strcasecmp($a['tipo'], $b['tipo']);
    });
    return $salida;
}

/* ---------- El costo por centro de costo ----------
   Es el corte que pide contabilidad: cuánto de la factura de Microsoft le toca
   a cada centro. Se arma sumando lo que ya se repartió por persona, así el total
   siempre cuadra con la factura.

   Las personas sin centro quedan juntas en "Sin centro de costo": no se reparten
   ni se esconden, porque son las que hay que ir a preguntarle a RRHH. */
/*
   EL COSTO POR SUCURSAL, SACADO DE LO QUE YA SE REPARTIO POR PERSONA

   Es la misma plata que la tabla por centro de costo, agrupada de otra forma.
   Al salir las dos de la misma fuente, el valor unitario es uno solo en todo el
   Excel y las dos tablas cuadran entre si y con la factura.

   El proveedor se pone por tipo de licencia, no por persona: Microsoft no
   registra de que compra salio el asiento de cada uno. Cuando un producto lo
   venden los dos, van los dos nombres.
*/
function costoPorSucursalLicenciasMs(array $detalleUsuarios, array $facturas): array {
    $provDeTipo = [];
    $fcDeTipo = [];
    foreach ($facturas as $f) {
        $tid = (int)($f['tipo_id'] ?? 0);
        if ($tid === 0) continue;
        $prov = trim((string)($f['proveedor'] ?? ''));
        $num  = trim((string)($f['factura_numero'] ?? ''));
        if ($prov !== '') $provDeTipo[$tid][$prov] = true;
        if ($num !== '')  $fcDeTipo[$tid][$num] = true;
    }

    $filas = [];
    foreach ($detalleUsuarios as $u) {
        $suc = trim((string)($u['sucursal'] ?? '')) ?: 'Sin sucursal';
        $tid = (int)($u['tipo_id'] ?? 0);
        $clave = $suc . '|' . $tid;
        if (!isset($filas[$clave])) {
            $filas[$clave] = [
                'sucursal'       => $suc,
                'tipo_id'        => $tid,
                'tipo'           => trim((string)($u['tipo'] ?? '')),
                'proveedor'      => isset($provDeTipo[$tid]) ? implode(' + ', array_keys($provDeTipo[$tid])) : '',
                'factura_numero' => isset($fcDeTipo[$tid])   ? implode(' / ', array_keys($fcDeTipo[$tid]))   : '',
                'cantidad'       => 0,
                'valor_total'    => 0.0,
            ];
        }
        $filas[$clave]['cantidad']++;
        $filas[$clave]['valor_total'] += (float)($u['valor'] ?? 0);
    }
    /* Un solo precio por tipo de licencia, no uno por sucursal: sacado fila
       por fila, el redondeo al peso del reparto deja la misma licencia a
       8.421,80 en una sucursal y 8.421,67 en otra, y leido en la planilla
       parece que cada sucursal paga distinto. */
    $totalTipo = [];
    $cantTipo = [];
    foreach ($filas as $v) {
        $totalTipo[$v['tipo_id']] = ($totalTipo[$v['tipo_id']] ?? 0) + $v['valor_total'];
        $cantTipo[$v['tipo_id']]  = ($cantTipo[$v['tipo_id']] ?? 0) + $v['cantidad'];
    }
    foreach ($filas as $k => $v) {
        $c = $cantTipo[$v['tipo_id']] ?? 0;
        $filas[$k]['valor_unitario'] = $c > 0 ? $totalTipo[$v['tipo_id']] / $c : 0.0;
    }

    uasort($filas, function ($a, $b) {
        $aSin = $a['sucursal'] === 'Sin sucursal' ? 1 : 0;
        $bSin = $b['sucursal'] === 'Sin sucursal' ? 1 : 0;
        if ($aSin !== $bSin) return $aSin - $bSin;
        $c = strcasecmp($a['sucursal'], $b['sucursal']);
        if ($c !== 0) return $c;
        return $a['tipo_id'] <=> $b['tipo_id'];
    });
    return array_values($filas);
}

/*
   LAS QUE ESTAN PAGADAS Y NO LAS TIENE NADIE

   Al repartir entre los que la usan, lo que se paga de mas queda adentro del
   valor de cada persona y deja de verse. Esto es para la nota al pie: que no se
   pierda de vista, porque es lo que hay que reclamarle al proveedor.

   OJO: la cantidad de la factura de Claro no la manda Claro —su detalle trae el
   monto y nada mas—, la copia el sistema del CSV de productos del tenant. Por
   eso la nota dice "compradas", no "cobradas".
*/
function licenciasSinUsarLicenciasMs(array $facturas, array $detalleUsuarios, array $catalogo): array {
    $compradas = [];
    foreach ($facturas as $f) {
        $tid = (int)($f['tipo_id'] ?? 0);
        if ($tid === 0) continue;
        $compradas[$tid] = ($compradas[$tid] ?? 0) + (int)($f['cantidad'] ?? 0);
    }
    $enUso = [];
    foreach ($detalleUsuarios as $u) {
        $tid = (int)($u['tipo_id'] ?? 0);
        if ($tid === 0) continue;
        $enUso[$tid] = ($enUso[$tid] ?? 0) + 1;
    }

    $out = [];
    foreach ($compradas as $tid => $n) {
        $usadas = $enUso[$tid] ?? 0;
        if ($n <= $usadas) continue;
        $out[] = [
            'tipo'      => $catalogo['tipos'][$tid]['nombre'] ?? '',
            'compradas' => $n,
            'en_uso'    => $usadas,
            'sin_usar'  => $n - $usadas,
        ];
    }
    return $out;
}

/* ---------- Las sucursales que trabajan con centro de costo ----------
   Recursos Humanos define centros solo para estas: las demas se cargan por
   sucursal. Esta escrito aca y no repetido en cada funcion, para que sumar
   una sucursal sea cambiar una linea.

   Cuando RRHH mande los centros de otra sucursal, se agrega a la lista. */
function sucursalesConCentroLicenciasMs(): array {
    return ['Casa Matriz', 'Sala de Ventas'];
}

/* Si la persona es de una sucursal que trabaja con centro de costo. */
function entraEnElCorteDeCentrosLicMs(array $u, array $sucursales): bool {
    if (!$sucursales) return true;   // sin lista, entran todas
    $suya = normalizarNombreLic((string)($u['sucursal'] ?? ''));
    foreach ($sucursales as $s) {
        if (normalizarNombreLic($s) === $suya) return true;
    }
    return false;
}

/* ---------- El detalle persona por persona, ordenado por centro de costo ----------
   Es la tabla que se armaba a mano en Excel para contabilidad: una fila por
   persona y por licencia, con su correo, que licencia es, cuanto vale y a que
   centro se carga.

   Una persona con dos licencias sale dos veces, que es como se cobra. Se ordena
   por centro y dentro de cada uno por nombre, y "Sin centro de costo" queda al
   final para que no se confunda con un centro de verdad. */
function detallePorCentroLicenciasMs(array $detalleUsuarios, ?array $sucursales = null): array {
    if ($sucursales === null) $sucursales = sucursalesConCentroLicenciasMs();
    $filas = [];
    foreach ($detalleUsuarios as $u) {
        if (!entraEnElCorteDeCentrosLicMs($u, $sucursales)) continue;
        $centro = trim((string)($u['centro_costo'] ?? ''));
        $filas[] = [
            'centro_costo' => $centro !== '' ? $centro : 'Sin centro de costo',
            'nombre' => trim((string)($u['nombre'] ?? '')),
            'upn' => trim((string)($u['upn'] ?? '')),
            'tipo' => trim((string)($u['tipo'] ?? '')),
            'valor' => (float)($u['valor'] ?? 0),
            'sucursal' => trim((string)($u['sucursal'] ?? '')),
        ];
    }

    usort($filas, function ($a, $b) {
        $aSin = $a['centro_costo'] === 'Sin centro de costo' ? 1 : 0;
        $bSin = $b['centro_costo'] === 'Sin centro de costo' ? 1 : 0;
        if ($aSin !== $bSin) return $aSin - $bSin;
        $c = strcasecmp($a['centro_costo'], $b['centro_costo']);
        if ($c !== 0) return $c;
        $n = strcasecmp($a['nombre'] !== '' ? $a['nombre'] : $a['upn'],
                        $b['nombre'] !== '' ? $b['nombre'] : $b['upn']);
        if ($n !== 0) return $n;
        return strcasecmp($a['tipo'], $b['tipo']);
    });

    return $filas;
}
function costoPorCentroLicenciasMs(array $detalleUsuarios, array $catalogo, ?array $sucursales = null): array {
    if ($sucursales === null) $sucursales = sucursalesConCentroLicenciasMs();
    $porCentro = [];
    foreach ($detalleUsuarios as $u) {
        /* Solo las sucursales que trabajan con centro de costo. Si entraran todas,
           quedaría una fila enorme de "Sin centro de costo" que no es un centro:
           son las demás sucursales, que se cargan por sucursal. */
        if (!entraEnElCorteDeCentrosLicMs($u, $sucursales)) continue;

        $centro = trim((string)($u['centro_costo'] ?? ''));
        if ($centro === '') $centro = 'Sin centro de costo';
        $tipo = trim((string)($u['tipo'] ?? ''));
        $upn = mb_strtolower(trim((string)($u['upn'] ?? '')), 'UTF-8');

        if (!isset($porCentro[$centro])) {
            $porCentro[$centro] = ['centro' => $centro, 'licencias' => 0, 'total' => 0.0, 'personas' => [], 'por_tipo' => []];
        }
        $porCentro[$centro]['licencias']++;
        $porCentro[$centro]['total'] += (float)($u['valor'] ?? 0);
        if ($upn !== '') $porCentro[$centro]['personas'][$upn] = true;
        $porCentro[$centro]['por_tipo'][$tipo] = ($porCentro[$centro]['por_tipo'][$tipo] ?? 0) + (float)($u['valor'] ?? 0);
    }

    foreach ($porCentro as $k => $v) {
        $porCentro[$k]['personas'] = count($v['personas']);
    }

    /* De mayor a menor plata, y "Sin centro de costo" siempre al final para que
       no se confunda con un centro de verdad. */
    uasort($porCentro, function ($a, $b) {
        $aSin = $a['centro'] === 'Sin centro de costo' ? 1 : 0;
        $bSin = $b['centro'] === 'Sin centro de costo' ? 1 : 0;
        if ($aSin !== $bSin) return $aSin - $bSin;
        return $b['total'] <=> $a['total'];
    });

    return array_values($porCentro);
}

/* Las personas que tienen licencia pero a las que RRHH no les puso centro de
   costo. Hay que preguntarlas: su plata queda sin repartir a ningún centro. */
function sinCentroLicenciasMs(array $detalleUsuarios, ?array $sucursales = null): array {
    if ($sucursales === null) $sucursales = sucursalesConCentroLicenciasMs();
    $out = [];
    foreach ($detalleUsuarios as $u) {
        /* Igual que arriba: solo se reclama por las sucursales que trabajan con
           centro de costo. */
        if (!entraEnElCorteDeCentrosLicMs($u, $sucursales)) continue;
        if (trim((string)($u['centro_costo'] ?? '')) !== '') continue;
        $upn = mb_strtolower(trim((string)($u['upn'] ?? '')), 'UTF-8');
        if ($upn === '') continue;
        if (!isset($out[$upn])) {
            $out[$upn] = ['upn' => $upn, 'nombre' => trim((string)($u['nombre'] ?? '')), 'sucursal' => trim((string)($u['sucursal'] ?? '')), 'licencias' => 0, 'total' => 0.0];
        }
        $out[$upn]['licencias']++;
        $out[$upn]['total'] += (float)($u['valor'] ?? 0);
    }
    uasort($out, function ($a, $b) { return $b['total'] <=> $a['total']; });
    return array_values($out);
}

/* ---------- Áreas que no coinciden ----------
   El área del tenant y la del maestro discrepan en bastantes personas. Manda
   la del tenant, pero la lista de diferencias sirve para ir corrigiendo el
   maestro; si no se muestra, nadie se enteraría. Una fila por persona. */
function diferenciasAreaLicenciasMs(array $detalleUsuarios): array {
    $vistos = [];
    foreach ($detalleUsuarios as $u) {
        $upn = trim((string)($u['upn'] ?? ''));
        if ($upn === '' || isset($vistos[$upn])) continue;
        $csv = trim((string)($u['area_csv'] ?? ''));
        $maestro = trim((string)($u['area_maestro'] ?? ''));

        if ($csv !== '' && $maestro !== '' && normalizarNombreLic($csv) !== normalizarNombreLic($maestro)) {
            $caso = 'distinta';
        } elseif ($csv === '' && $maestro !== '') {
            $caso = 'solo el maestro';
        } elseif ($csv !== '' && $maestro === '') {
            $caso = 'solo el tenant';
        } elseif ($csv === '' && $maestro === '') {
            $caso = 'sin área en ninguno';
        } else {
            continue;   // coinciden: no hay nada que revisar
        }

        $vistos[$upn] = [
            'upn' => $upn,
            'nombre' => trim((string)($u['nombre'] ?? '')),
            'sucursal' => trim((string)($u['sucursal'] ?? '')),
            'area_csv' => $csv,
            'area_maestro' => $maestro,
            'usada' => trim((string)($u['area'] ?? '')),
            'caso' => $caso,
        ];
    }

    $salida = array_values($vistos);
    usort($salida, function ($a, $b) {
        $orden = ['distinta' => 0, 'solo el tenant' => 1, 'solo el maestro' => 2, 'sin área en ninguno' => 3];
        $c = ($orden[$a['caso']] ?? 9) - ($orden[$b['caso']] ?? 9);
        if ($c !== 0) return $c;
        return strcasecmp($a['nombre'] !== '' ? $a['nombre'] : $a['upn'], $b['nombre'] !== '' ? $b['nombre'] : $b['upn']);
    });
    return $salida;
}

/* ---------- Costo por área ----------
   Se agrupa el detalle por usuario, así el total por área suma exactamente lo
   mismo que el total por sucursal: es la misma plata mirada de otra forma. */
function costoPorAreaLicenciasMs(array $detalleUsuarios, array $catalogo): array {
    $tipos = [];
    foreach ($catalogo['tipos'] as $t) if ($t['facturable']) $tipos[$t['id']] = $t['nombre'];

    /* "Logistica" y "Logística" son la misma área: se agrupa por el nombre
       normalizado y se muestra la forma que más personas tienen. Hace falta
       porque el área puede venir del CSV del tenant, que no está normalizado. */
    $formas = [];
    foreach ($detalleUsuarios as $u) {
        $area = trim((string)($u['area'] ?? '')) ?: 'Sin área';
        $formas[normalizarNombreLic($area)][$area] = ($formas[normalizarNombreLic($area)][$area] ?? 0) + 1;
    }
    $etiqueta = [];
    foreach ($formas as $clave => $variantes) {
        arsort($variantes);
        $etiqueta[$clave] = (string)array_key_first($variantes);
    }

    $filas = [];
    foreach ($detalleUsuarios as $u) {
        $area = trim((string)($u['area'] ?? '')) ?: 'Sin área';
        $clave = normalizarNombreLic($area);
        $nombre = $etiqueta[$clave] ?? $area;
        $tipoId = (int)($u['tipo_id'] ?? 0);
        if (!isset($filas[$clave])) $filas[$clave] = ['area' => $nombre, 'usuarios' => [], 'cantidades' => [], 'total' => 0.0];
        $filas[$clave]['usuarios'][(string)$u['upn']] = true;
        $filas[$clave]['cantidades'][$tipoId] = ($filas[$clave]['cantidades'][$tipoId] ?? 0) + 1;
        $filas[$clave]['total'] += (float)$u['valor'];
    }

    $salida = [];
    foreach ($filas as $f) {
        $f['usuarios'] = count($f['usuarios']);
        $salida[] = $f;
    }
    usort($salida, function ($a, $b) {
        $aSin = $a['area'] === 'Sin área' ? 1 : 0;
        $bSin = $b['area'] === 'Sin área' ? 1 : 0;
        if ($aSin !== $bSin) return $aSin - $bSin;
        if ($a['total'] !== $b['total']) return ($b['total'] < $a['total']) ? -1 : 1;
        return strcasecmp($a['area'], $b['area']);
    });
    return ['tipos' => $tipos, 'filas' => $salida];
}

/* ---------- Lo guardado de un período ---------- */
function lineasGuardadasLicenciasMs(PDO $pdo, int $periodoId): array {
    $st = $pdo->prepare("SELECT * FROM licencias_ms_usuarios WHERE periodo_id = ?");
    $st->execute([$periodoId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function facturasGuardadasLicenciasMs(PDO $pdo, int $periodoId): array {
    $st = $pdo->prepare("SELECT * FROM licencias_ms_facturas WHERE periodo_id = ? ORDER BY proveedor ASC, id ASC");
    $st->execute([$periodoId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function suscripcionesGuardadasLicenciasMs(PDO $pdo, int $periodoId): array {
    $st = $pdo->prepare("SELECT * FROM licencias_ms_suscripciones WHERE periodo_id = ? ORDER BY id ASC");
    $st->execute([$periodoId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function desgloseGuardadoLicenciasMs(PDO $pdo, int $periodoId): array {
    $catalogo = catalogoLicenciasMs($pdo);
    return repartirLicenciasMs(
        lineasGuardadasLicenciasMs($pdo, $periodoId),
        facturasGuardadasLicenciasMs($pdo, $periodoId),
        suscripcionesGuardadasLicenciasMs($pdo, $periodoId),
        $catalogo,
        promediarMixtosLicenciasMs($pdo)
    );
}

/* Regla para las licencias que venden los dos proveedores: juntarlas y que
   todas cuesten lo mismo (por defecto), o repartirlas entre proveedores
   respetando el precio de cada factura. Se cambia con una fila en config. */
function promediarMixtosLicenciasMs(PDO $pdo): bool {
    try {
        $st = $pdo->prepare("SELECT valor FROM licencias_ms_config WHERE clave = ? LIMIT 1");
        $st->execute(['promediar_mixtos']);
        $v = $st->fetchColumn();
        if ($v !== false) return trim((string)$v) !== '0';
    } catch (Throwable $e) {
        // Sin config todavía: manda el valor por defecto.
    }
    return true;
}
