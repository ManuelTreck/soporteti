<?php
/* =========================================================
   STARLINK — desglose por ubicación
   La factura del proveedor llega por un monto total sin decir qué gastó
   cada antena. El desglose sí está en el "Recibo" que entrega la cuenta
   Starlink: acá se lee ese PDF, se agrupa y se compara con la factura.

   El nombre de cada antena sale TAL CUAL del recibo y no se cruza con el
   maestro de sucursales: en la cuenta hay antenas que son casas del dueño
   ("Casa Sebastian R.M.", "Casa Zapallar Sebastian R.H.") y no corresponden
   a ninguna sucursal del sistema.
   ========================================================= */

/* Diferencia que se acepta entre el desglose y el monto facturado: los
   importes del PDF traen redondeos de $1 por línea. */
const STARLINK_TOLERANCIA = 10;

function asegurarTablasStarlink(PDO $pdo): void {
    /* Una fila por importación mensual. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS starlink_cuentas (
            id INT AUTO_INCREMENT PRIMARY KEY,
            recibo_numero VARCHAR(60) DEFAULT NULL,
            cuenta VARCHAR(60) DEFAULT NULL,
            fecha_recibo DATE DEFAULT NULL,
            periodo CHAR(7) DEFAULT NULL,
            total_lineas DECIMAL(14,2) NOT NULL DEFAULT 0,
            total_pdf DECIMAL(14,2) NOT NULL DEFAULT 0,
            factura_numero VARCHAR(60) DEFAULT NULL,
            factura_fecha DATE DEFAULT NULL,
            factura_monto DECIMAL(14,2) DEFAULT NULL,
            cuadra TINYINT(1) NOT NULL DEFAULT 0,
            archivo_desglose VARCHAR(255) DEFAULT NULL,
            archivo_factura VARCHAR(255) DEFAULT NULL,
            hash_desglose CHAR(40) DEFAULT NULL,
            creado_por VARCHAR(120) DEFAULT NULL,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_hash (hash_desglose),
            KEY idx_periodo (periodo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* Una fila por línea del PDF. El desglose se recalcula
       desde acá, no se guarda repetido. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS starlink_lineas (
            id INT AUTO_INCREMENT PRIMARY KEY,
            cuenta_id INT NOT NULL,
            tabla VARCHAR(12) NOT NULL DEFAULT 'servicio',
            linea_num INT NOT NULL DEFAULT 0,
            descripcion VARCHAR(255) DEFAULT NULL,
            kit VARCHAR(60) DEFAULT NULL,
            sucursal_pdf VARCHAR(120) DEFAULT NULL,
            sucursal VARCHAR(120) DEFAULT NULL,
            cantidad INT NOT NULL DEFAULT 1,
            precio_unitario DECIMAL(14,2) NOT NULL DEFAULT 0,
            impuesto DECIMAL(14,2) NOT NULL DEFAULT 0,
            importe DECIMAL(14,2) NOT NULL DEFAULT 0,
            KEY idx_cuenta (cuenta_id),
            KEY idx_kit (kit)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    /* Memoria del nombre de cada antena. Solo se usa de respaldo, cuando el
       recibo no trae el nombre: si el PDF lo dice, manda el PDF. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS starlink_antenas (
            kit VARCHAR(60) NOT NULL PRIMARY KEY,
            sucursal VARCHAR(120) NOT NULL,
            nombre_pdf VARCHAR(120) DEFAULT NULL,
            actualizado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/* ---------- Texto del PDF ----------
   "-table" respeta las columnas del desglose mucho mejor que "-layout",
   que descoloca los importes. */
function textoPdfStarlink(string $ruta, string $modo = '-table'): string {
    if (!function_exists('exec')) return '';
    $candidatos = [
        'pdftotext',
        'C:\\Program Files\\Git\\mingw64\\bin\\pdftotext.exe',
        'C:\\xampp\\pdftotext.exe',
    ];
    foreach ($candidatos as $bin) {
        // Ruta absoluta que no existe: se descarta antes de invocarla.
        if (strpos($bin, ':') !== false && !is_file($bin)) continue;
        $exe = (strpos($bin, ' ') !== false) ? '"' . $bin . '"' : $bin;
        $lineas = [];
        $codigo = 1;
        @exec($exe . ' ' . $modo . ' -enc UTF-8 ' . escapeshellarg($ruta) . ' - 2>&1', $lineas, $codigo);
        // El código de salida es el único indicador que no depende del idioma.
        if ($codigo !== 0) continue;
        $texto = implode("\n", $lineas);
        // Un escaneo devuelve solo saltos de línea y de página: eso no es texto.
        return (trim($texto, " \t\n\r\0\x0B\x0C") !== '') ? $texto : '';
    }
    return '';
}

/* Sin tildes ni mayúsculas, solo para juntar el mismo nombre escrito distinto
   ("Viña del mar" y "Viña del Mar" son la misma ubicación). No traduce ni
   asocia nada al maestro de sucursales: el nombre vale tal como viene del PDF. */
function normalizarSucursalStarlink($valor): string {
    $txt = mb_strtolower(trim((string)$valor), 'UTF-8');
    $txt = str_replace(
        ['á','é','í','ó','ú','ñ','ü','Á','É','Í','Ó','Ú','Ñ','Ü'],
        ['a','e','i','o','u','n','u','a','e','i','o','u','n','u'],
        $txt
    );
    $txt = preg_replace('/[^a-z0-9 ]+/u', ' ', $txt);
    return trim(preg_replace('/\s+/', ' ', $txt));
}

/* "CLP 774.504" o "$774.504" -> 774504.0 */
function montoStarlink($valor): float {
    $limpio = preg_replace('/[^0-9]/', '', (string)$valor);
    return $limpio === '' ? 0.0 : (float)$limpio;
}

/* "martes, 21 de julio de 2026" -> "2026-07-21" */
function fechaStarlinkDesdeTexto(string $texto): ?string {
    $meses = [
        'enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6,
        'julio' => 7, 'agosto' => 8, 'septiembre' => 9, 'setiembre' => 9,
        'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12,
    ];
    $t = normalizarSucursalStarlink($texto);
    if (preg_match('/(\d{1,2}) de ([a-z]+) de (\d{4})/', $t, $m) && isset($meses[$m[2]])) {
        return sprintf('%04d-%02d-%02d', (int)$m[3], $meses[$m[2]], (int)$m[1]);
    }
    /* Formatos numéricos, por si el PDF cambia. */
    if (preg_match('/(\d{4})-(\d{2})-(\d{2})/', (string)$texto, $m)) {
        return sprintf('%04d-%02d-%02d', (int)$m[1], (int)$m[2], (int)$m[3]);
    }
    if (preg_match('#(\d{1,2})[/-](\d{1,2})[/-](\d{4})#', (string)$texto, $m)) {
        return sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
    }
    return null;
}

/* ---------- El desglose de la cuenta Starlink ----------
   Cada línea de la tabla ocupa dos o tres renglones del texto: los números y
   el siguiente con "<Sucursal> KIT<id>".

   Ojo con el armado del PDF, que no siempre es igual: cuando la descripción es
   larga se parte en dos renglones y los importes se descuadran. Se han visto
   estas tres formas para la misma tabla:

       1  ...descripción...  1  CLP 17.647  CLP 3.353  CLP 21.000     (todo junto)
       1  ...resto desc...   1  CLP 17.647  CLP 3.353  21.000         (el CLP quedó arriba)
       7  ...descripción...  1  CLP 42.017  CLP 7.983  CLP            (el monto quedó abajo)

   Por eso no sirve una expresión rígida: se ubica el primer "CLP", la cantidad
   es el último número entero antes de ese punto, y los importes son los
   números que vengan después —incluido el que se haya ido al renglón
   siguiente—. El importe es siempre el último. */
function parsearDesgloseStarlink(string $texto): array {
    /* Se trabaja solo con los renglones que tienen algo: pdftotext deja líneas
       en blanco entre filas y "el renglón siguiente" no siempre es el de al
       lado. */
    $utiles = [];
    foreach (preg_split('/\r\n|\r|\n/', $texto) as $r) {
        $r = rtrim((string)$r);
        if (trim($r) !== '') $utiles[] = $r;
    }

    $lineas = [];
    $tablaActual = 'servicio';
    $reAntena = '/^\s*(.+?)\s+(KIT[A-Z0-9]+)\s*$/u';

    $total = count($utiles);
    for ($i = 0; $i < $total; $i++) {
        $renglon = $utiles[$i];

        /* La segunda tabla del PDF se titula "líneas adicionales". */
        if (stripos($renglon, 'adicionales') !== false && stripos($renglon, 'nea') !== false) {
            $tablaActual = 'adicional';
            continue;
        }

        /* Toda fila del detalle empieza con su número. */
        if (!preg_match('/^\s*(\d{1,3})\s+(.*)$/u', $renglon, $m)) continue;
        $numeroFila = (int)$m[1];
        $resto = $m[2];
        if (stripos($resto, 'CLP') === false) continue;

        /* Si el renglón termina en "CLP", el monto se fue al de abajo. */
        $usadoSiguiente = false;
        if (preg_match('/CLP\s*$/u', $resto) && $i + 1 < $total) {
            $resto .= ' ' . trim($utiles[$i + 1]);
            $usadoSiguiente = true;
        }

        $corte = stripos($resto, 'CLP');
        $antesDeMonto = substr($resto, 0, $corte);
        /* Los KIT traen números pegados: se sacan antes de leer los importes. */
        $despues = preg_replace('/KIT[A-Z0-9]+/u', ' ', substr($resto, $corte));

        /* La cantidad es el último entero antes del primer importe. */
        if (!preg_match_all('/\b(\d{1,4})\b/u', $antesDeMonto, $ints) || !$ints[1]) continue;
        $cantidad = (int)end($ints[1]);

        /* Los importes: con o sin el "CLP" adelante. El último es el importe. */
        if (!preg_match_all('/(\d[\d.]*)/u', $despues, $montos) || count($montos[1]) < 2) continue;
        $importes = array_map('montoStarlink', $montos[1]);
        $importe = (float)end($importes);
        if ($importe <= 0) continue;
        $precio = count($importes) >= 3 ? $importes[0] : 0.0;
        $impuesto = count($importes) >= 3 ? $importes[1] : 0.0;

        /* Las antenas del cargo. Hasta octubre 2026 venía una sola, en el renglón
           de abajo. Desde noviembre Starlink junta varias en el mismo cargo
           ("Cant. 3"): la primera viene en la misma fila del cargo y las demás en
           los renglones de abajo, una por renglón:

               1  Puerto Montt KIT4030220556WD   3  CLP 17.647  CLP 10.059  63.000
                  Punta Arenas KIT4030220584FD
                  Arica KIT403022052VV6

           Se juntan todas y el importe se reparte entre ellas: parejo, salvo que
           el recibo diga cuántas son de cada una, como en las recargas:

               1  12:00 a. m.)   24  CLP 14.706  CLP 67.059  CLP
                  Starlink B Santa Rosa KIT300475060 (13)  420.003
                  Valle IP Publica KIT40169505834B (11)
           */
        $antenas = [];   // kit => ['nombre' => ..., 'peso' => ...]
        $conPeso = false;
        $sumarAntena = function (string $renglon) use (&$antenas, &$conPeso): bool {
            if (!preg_match('/^(.+?)\s+(KIT[A-Z0-9]+)\b(?:\s*\((\d+)\))?/u', trim($renglon), $a)) return false;
            $kit = $a[2];
            if (!isset($antenas[$kit])) {
                $peso = isset($a[3]) && $a[3] !== '' ? max(1, (int)$a[3]) : 1;
                if (isset($a[3]) && $a[3] !== '') $conPeso = true;
                $antenas[$kit] = ['nombre' => trim(preg_replace('/\s+/', ' ', $a[1])), 'peso' => $peso];
            }
            return true;
        };
        $sumarAntena($antesDeMonto);
        for ($j = $i + 1; $j < $total; $j++) {
            $siguiente = trim($utiles[$j]);
            /* La fila del cargo siguiente: aquí terminan las antenas de este. */
            if (preg_match('/^\d{1,3}\s+/u', $siguiente) && stripos($siguiente, 'CLP') !== false) break;
            if ($sumarAntena($siguiente)) continue;
            /* El renglón al que bajó el monto puede no traer antena: se sigue mirando. */
            if ($j === $i + 1 && $usadoSiguiente) continue;
            break;
        }

        $descripcion = trim(preg_replace('/\s+/', ' ', preg_replace('/KIT[A-Z0-9]+(\s*\(\d+\))?/u', '', $antesDeMonto)));
        if (!$antenas) {
            $lineas[] = [
                'tabla' => $tablaActual, 'linea_num' => $numeroFila, 'descripcion' => $descripcion,
                'cantidad' => max(1, $cantidad), 'precio_unitario' => $precio, 'impuesto' => $impuesto,
                'importe' => $importe, 'kit' => '', 'sucursal_pdf' => '',
            ];
            continue;
        }

        /* Una línea por antena, con su parte según su peso. Los pesos que sobran
           al redondear van a la última, para que la suma sea exactamente el
           importe del recibo. */
        $n = count($antenas);
        $pesoTotal = array_sum(array_column($antenas, 'peso'));
        $repartidoImp = 0.0;
        $repartidoImpuesto = 0.0;
        $k = 0;
        foreach ($antenas as $kit => $ant) {
            $k++;
            $ultima = $k === $n;
            $suImporte = $ultima ? $importe - $repartidoImp : round($importe * $ant['peso'] / $pesoTotal);
            $suImpuesto = $ultima ? $impuesto - $repartidoImpuesto : round($impuesto * $ant['peso'] / $pesoTotal);
            $repartidoImp += $suImporte;
            $repartidoImpuesto += $suImpuesto;
            $lineas[] = [
                'tabla' => $tablaActual,
                'linea_num' => $numeroFila,
                'descripcion' => $descripcion,
                /* 3 antenas con "Cant. 3": una cada una. Con "(13)" y "(11)": esas.
                   Una sola antena con "Cant. 4" (4 recargas): las 4 son suyas. */
                'cantidad' => $conPeso ? $ant['peso'] : ($n === 1 ? max(1, $cantidad) : max(1, (int)round($cantidad / $n))),
                'precio_unitario' => $precio,
                'impuesto' => $suImpuesto,
                'importe' => $suImporte,
                'kit' => $kit,
                'sucursal_pdf' => $ant['nombre'],
            ];
        }
    }

    /* Cabecera del recibo. */
    $recibo = '';
    if (preg_match('/\b(INV-[A-Z0-9-]+)/i', $texto, $m)) $recibo = trim($m[1]);
    $cuenta = '';
    if (preg_match('/\b(ACC-[A-Z0-9-]+)/i', $texto, $m)) $cuenta = trim($m[1]);
    $fecha = null;
    /* "Fecha del recibo: jueves, 1 de octubre de 2026" hasta septiembre; desde
       octubre "Fecha de Factura: viernes, 6 de noviembre de" con el año en el
       renglón de abajo. */
    if (preg_match('/Fecha\s+(?:del\s+recibo|de\s+factura)\s*:\s*[^\d\n]*(\d{1,2})\s+de\s+([a-záéíóúñ]+)\s+de\b[\s\S]{0,250}?\b(20\d{2})\b/isu', $texto, $m)) {
        $fecha = fechaStarlinkDesdeTexto($m[1] . ' de ' . $m[2] . ' de ' . $m[3]);
    }
    $totalPdf = 0.0;
    if (preg_match('/Cargos\s+totales\s*CLP\s*([\d.,]+)/iu', $texto, $m)) {
        $totalPdf = montoStarlink($m[1]);
    }

    $totalLineas = 0.0;
    foreach ($lineas as $l) $totalLineas += $l['importe'];

    return [
        'recibo_numero' => $recibo,
        'cuenta' => $cuenta,
        'fecha_recibo' => $fecha,
        'periodo' => $fecha ? substr($fecha, 0, 7) : null,
        'total_pdf' => $totalPdf,
        'total_lineas' => $totalLineas,
        'lineas' => $lineas,
    ];
}

/* ---------- La factura del proveedor ----------
   Mismos patrones que ya usa la importación de contratos.php, que están
   probados con estas facturas. */
function parsearFacturaProveedor(string $texto, string $nombreArchivo = ''): array {
    $plano = preg_replace('/[ \t]+/', ' ', $texto);

    $numero = '';
    if (preg_match('/FACTURA\s+ELECTR[ÓO]NICA\s+N[°º]?\s*([0-9]+)/iu', $plano, $m)) {
        $numero = trim($m[1]);
    } elseif (preg_match('/\bN[°º]\s*([0-9]{5,})\b/u', $plano, $m)) {
        $numero = trim($m[1]);
    } elseif (preg_match('/FC\s*([0-9]{5,})/iu', $nombreArchivo, $m)) {
        $numero = trim($m[1]);
    }

    /* La fecha de emisión no viene siempre con el mismo rótulo: unas facturas
       dicen "Fecha de emisión: 2026-07-01" y otras solo "Santiago, 31 de Julio
       de 2026" arriba, sin rótulo. Se prueba en ese orden y se deja de última
       la ciudad, para no confundirla con la fecha de vencimiento. */
    $fecha = null;
    if (preg_match('/Fecha\s+de\s+emisi[oó]n:?\s*([0-9]{4}-[0-9]{2}-[0-9]{2}|[0-9]{1,2}[\/-][0-9]{1,2}[\/-][0-9]{4})/iu', $plano, $m)) {
        $fecha = fechaStarlinkDesdeTexto($m[1]);
    } elseif (preg_match('/Fecha\s+de\s+emisi[oó]n:?\s*([0-9]{1,2} de [a-zA-ZáéíóúÁÉÍÓÚ]+ de [0-9]{4})/iu', $plano, $m)) {
        $fecha = fechaStarlinkDesdeTexto($m[1]);
    } elseif (preg_match('/^[^\n:]{0,40}?,\s*([0-9]{1,2} de [a-zA-ZáéíóúÁÉÍÓÚ]+ de [0-9]{4})/imu', $plano, $m)) {
        $fecha = fechaStarlinkDesdeTexto($m[1]);
    } elseif (preg_match('/Fecha[^\n:]*:?\s*([0-9]{1,2} de [a-zA-ZáéíóúÁÉÍÓÚ]+ de [0-9]{4})/u', $plano, $m)) {
        $fecha = fechaStarlinkDesdeTexto($m[1]);
    }

    /* ---- El total ----
       En estas facturas el rótulo "TOTAL" queda al final de una línea y el
       monto aparece un par de renglones más abajo, al final de otra línea
       cualquiera. Por eso no basta con buscarlo en la misma línea. */
    $monto = 0.0;

    /* 1) "TOTAL ... $ 1.214.008" en el mismo renglón. */
    if (preg_match_all('/\bTOTAL\b[^\n\d]{0,30}\$?\s*([0-9][\d.,]*)/iu', $plano, $todos) && !empty($todos[1])) {
        $monto = montoStarlink(end($todos[1]));
    }

    /* 2) El rótulo cierra su renglón: el monto es el primer importe que
          aparezca al final de los renglones siguientes. */
    if ($monto <= 0) {
        $renglones = preg_split('/\r\n|\r|\n/', $plano);
        $cuantos = count($renglones);
        for ($i = 0; $i < $cuantos; $i++) {
            if (!preg_match('/\bTOTAL\s*$/iu', rtrim($renglones[$i]))) continue;
            for ($j = $i + 1; $j < min($i + 6, $cuantos); $j++) {
                if (preg_match('/\$\s*([0-9][\d.]*)\s*$/u', rtrim($renglones[$j]), $m)) {
                    $monto = montoStarlink($m[1]);
                    break 2;
                }
            }
        }
    }

    /* 3) Último recurso: NETO + IVA, que sí vienen con su rótulo al lado. */
    if ($monto <= 0) {
        $neto = 0.0; $iva = 0.0;
        if (preg_match('/\bNETO\b[^\n$]*\$\s*([0-9][\d.,]*)/iu', $plano, $m)) $neto = montoStarlink($m[1]);
        if (preg_match('/\bIVA\b[^\n$]*?\$\s*([0-9][\d.,]*)/iu', $plano, $m)) $iva = montoStarlink($m[1]);
        if ($neto > 0) $monto = $neto + $iva;
    }

    /* 4) Facturas en el formato del recibo, con importes "CLP ...". */
    if ($monto <= 0 && preg_match_all('/CLP\s*([\d.,]+)/iu', $plano, $todos) && !empty($todos[1])) {
        $monto = montoStarlink(end($todos[1]));
    }

    return ['factura_numero' => $numero, 'factura_fecha' => $fecha, 'factura_monto' => $monto];
}

/* ---------- Agrupar ----------
   Es lo que antes se hacía a mano en el Excel: una fila por ubicación, con
   cuántas antenas tiene y la suma de sus importes (que ya incluyen IVA).
   Se agrupa por el nombre del PDF, sea sucursal o casa del dueño. */
function agruparPorSucursalStarlink(array $lineas): array {
    $grupos = [];
    foreach ($lineas as $l) {
        $sucursal = trim((string)($l['sucursal'] ?? ''));
        $clave = $sucursal !== '' ? normalizarSucursalStarlink($sucursal) : '__sin_asignar__';
        if (!isset($grupos[$clave])) {
            $grupos[$clave] = [
                'sucursal' => $sucursal !== '' ? $sucursal : 'Sin nombre',
                'antenas' => [],
                'importe' => 0.0,
                'lineas' => 0,
            ];
        }
        $kit = trim((string)($l['kit'] ?? ''));
        if ($kit !== '') $grupos[$clave]['antenas'][$kit] = true;
        $grupos[$clave]['importe'] += (float)($l['importe'] ?? 0);
        $grupos[$clave]['lineas']++;
    }

    $salida = [];
    foreach ($grupos as $g) {
        $salida[] = [
            'sucursal' => $g['sucursal'],
            'antenas' => count($g['antenas']),
            'importe' => $g['importe'],
            'lineas' => $g['lineas'],
        ];
    }
    /* "Sin asignar" al final; el resto alfabético, como la planilla. */
    usort($salida, function ($a, $b) {
        $aSin = $a['sucursal'] === 'Sin nombre' ? 1 : 0;
        $bSin = $b['sucursal'] === 'Sin nombre' ? 1 : 0;
        if ($aSin !== $bSin) return $aSin - $bSin;
        return strcasecmp($a['sucursal'], $b['sucursal']);
    });
    return $salida;
}

/* Le pone nombre a cada línea usando SOLO lo que dice el PDF.
   No se cruza con el maestro de sucursales a propósito: entre las antenas hay
   casas del dueño ("Casa Zapallar Sebastian R.H.") que no son sucursales, así
   que el nombre del recibo es el que manda.

   Orden: 1) el nombre que trae la línea; 2) el que traiga otra línea del mismo
   KIT en el mismo PDF (el cargo del terminal y su bloque de datos vienen en
   filas separadas); 3) lo recordado de ese KIT en meses anteriores, solo si el
   PDF no dice nada. */
function resolverSucursalesStarlink(PDO $pdo, array $lineas, array $nombresConocidos = []): array {
    asegurarTablasStarlink($pdo);

    /* Nombre por KIT dentro de este mismo PDF. */
    $porKitEnPdf = [];
    foreach ($lineas as $l) {
        $kit = trim((string)($l['kit'] ?? ''));
        $nombre = trim((string)($l['sucursal_pdf'] ?? ''));
        if ($kit !== '' && $nombre !== '' && !isset($porKitEnPdf[$kit])) $porKitEnPdf[$kit] = $nombre;
    }

    /* Lo aprendido en importaciones anteriores, como último recurso. */
    $recordadas = [];
    foreach ($pdo->query("SELECT kit, sucursal FROM starlink_antenas") as $fila) {
        $recordadas[(string)$fila['kit']] = (string)$fila['sucursal'];
    }

    $sinResolver = [];
    foreach ($lineas as $i => $l) {
        $kit = trim((string)($l['kit'] ?? ''));
        $nombrePdf = trim((string)($l['sucursal_pdf'] ?? ''));

        $nombre = $nombrePdf;
        if ($nombre === '' && $kit !== '' && isset($porKitEnPdf[$kit])) $nombre = $porKitEnPdf[$kit];
        if ($nombre === '' && $kit !== '' && isset($recordadas[$kit]))  $nombre = $recordadas[$kit];

        $lineas[$i]['sucursal'] = $nombre;
        /* Solo queda pendiente lo que el PDF no nombró de ninguna forma. */
        if ($nombre === '') {
            $clave = $kit !== '' ? $kit : 'linea_' . $i;
            if (!isset($sinResolver[$clave])) {
                $sinResolver[$clave] = [
                    'kit' => $kit,
                    'nombre_pdf' => '',
                    'descripcion' => trim((string)($l['descripcion'] ?? '')),
                ];
            }
        }
    }

    return ['lineas' => $lineas, 'sin_resolver' => array_values($sinResolver)];
}

/* Nombres que ya se han visto en los recibos: sirven para el desplegable
   cuando hay que ponerle nombre a una antena a mano. Nada de esto sale del
   maestro de sucursales. */
function nombresConocidosStarlink(PDO $pdo): array {
    asegurarTablasStarlink($pdo);
    $lista = [];
    $agregar = function ($nombre) use (&$lista) {
        $nombre = trim((string)$nombre);
        if ($nombre === '') return;
        foreach ($lista as $ya) {
            if (normalizarSucursalStarlink($ya) === normalizarSucursalStarlink($nombre)) return;
        }
        $lista[] = $nombre;
    };
    try {
        foreach ($pdo->query("SELECT DISTINCT sucursal FROM starlink_lineas WHERE sucursal <> ''") as $f) $agregar($f['sucursal']);
        foreach ($pdo->query("SELECT DISTINCT sucursal FROM starlink_antenas WHERE sucursal <> ''") as $f) $agregar($f['sucursal']);
    } catch (Throwable $e) {
        // Primera importación: el desplegable queda con lo que traiga el PDF.
    }
    usort($lista, function ($a, $b) { return strcasecmp($a, $b); });
    return $lista;
}

/* El desglose guardado de una importación. */
function desgloseGuardadoStarlink(PDO $pdo, int $cuentaId): array {
    $st = $pdo->prepare("SELECT * FROM starlink_lineas WHERE cuenta_id = ? ORDER BY tabla DESC, linea_num ASC");
    $st->execute([$cuentaId]);
    return agruparPorSucursalStarlink($st->fetchAll(PDO::FETCH_ASSOC));
}
