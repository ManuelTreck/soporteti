<?php
/* VER_CONTADORES_HISTORIAL_SUBIDA_2026_06_04
   Historial mensual de contadores + carga mensual por HH desde CSV/XLSX.
   - Mantiene consulta histórica por mes/año/HH.
   - Agrega apartado para subir el contador del siguiente mes.
   - Guarda/actualiza en historial_contadores por HH + mes + año.
   - Actualiza impresoras.ultimo_contador si existe la columna.
*/
ini_set('display_errors', 1);
error_reporting(E_ALL);

require 'conexion.php';
require 'auth.php';

$meses = [
    '01' => 'Enero', '02' => 'Febrero', '03' => 'Marzo', '04' => 'Abril',
    '05' => 'Mayo', '06' => 'Junio', '07' => 'Julio', '08' => 'Agosto',
    '09' => 'Septiembre', '10' => 'Octubre', '11' => 'Noviembre', '12' => 'Diciembre'
];

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function columnaExisteContador(PDO $pdo, $tabla, $columna) {
    static $cache = [];
    $key = $tabla . '.' . $columna;
    if (array_key_exists($key, $cache)) return $cache[$key];

    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `$tabla` LIKE ?");
        $stmt->execute([$columna]);
        $cache[$key] = (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

function normalizarHeaderContador($txt) {
    $txt = trim((string)$txt);
    $txt = preg_replace('/^\xEF\xBB\xBF/', '', $txt);
    $txt = mb_strtolower($txt, 'UTF-8');
    $txt = str_replace(
        ['á','é','í','ó','ú','ñ','ü','/','\\','.',':',';','_', '-'],
        ['a','e','i','o','u','n','u',' ',' ',' ',' ',' ',' ',' '],
        $txt
    );
    $txt = preg_replace('/\s+/', ' ', $txt);
    return trim($txt);
}

function normalizarNumeroContador($valor) {
    $valor = trim((string)$valor);
    if ($valor === '') return null;

    $valor = preg_replace('/[^0-9,\.\-]/', '', $valor);
    if ($valor === '' || $valor === '-') return null;

    // Formato chileno: 341.730 => 341730. Si trae coma decimal, se elimina decimal.
    if (strpos($valor, ',') !== false && strpos($valor, '.') !== false) {
        $valor = str_replace('.', '', $valor);
        $valor = preg_replace('/,.*$/', '', $valor);
    } elseif (strpos($valor, ',') !== false) {
        $valor = preg_replace('/,.*$/', '', $valor);
    } else {
        // Si tiene puntos, se asumen como separador de miles.
        $valor = str_replace('.', '', $valor);
    }

    if (!is_numeric($valor)) return null;
    return (int)$valor;
}

/*
   Un número con decimales, como los trae la prefactura: "0,0113", "922,34",
   "35,3803". Acá la coma SÍ es decimal y hay que conservarla, al contrario de
   normalizarNumeroContador(), que redondea porque los contadores son enteros.
*/
function normalizarDecimalContador($valor) {
    $valor = trim((string)$valor);
    if ($valor === '') return null;

    $valor = preg_replace('/[^0-9,\.\-]/', '', $valor);
    if ($valor === '' || $valor === '-') return null;

    if (strpos($valor, ',') !== false && strpos($valor, '.') !== false) {
        /* "1.234,56": el punto es de miles y la coma decimal. */
        $valor = str_replace('.', '', $valor);
        $valor = str_replace(',', '.', $valor);
    } elseif (strpos($valor, ',') !== false) {
        $valor = str_replace(',', '.', $valor);
    }

    return is_numeric($valor) ? (float)$valor : null;
}

function normalizarHHContador($hh) {
    $hh = trim((string)$hh);
    $hh = preg_replace('/^\xEF\xBB\xBF/', '', $hh);
    $hh = preg_replace('/[^0-9A-Za-z]/', '', $hh);
    return trim($hh);
}

function detectarDelimiterCsv($linea) {
    $delims = [";", ",", "\t", "|"];
    $best = ";";
    $bestCount = -1;
    foreach ($delims as $d) {
        $count = substr_count($linea, $d);
        if ($count > $bestCount) {
            $best = $d;
            $bestCount = $count;
        }
    }
    return $best;
}

function convertirUtf8Seguro($valor) {
    $valor = (string)$valor;
    if (!mb_check_encoding($valor, 'UTF-8')) {
        $valor = mb_convert_encoding($valor, 'UTF-8', 'ISO-8859-1,Windows-1252,UTF-8');
    }
    return $valor;
}

function leerCsvContadores($path) {
    $rows = [];
    $fh = fopen($path, 'r');
    if (!$fh) return $rows;

    $first = fgets($fh);
    if ($first === false) {
        fclose($fh);
        return $rows;
    }

    $first = convertirUtf8Seguro($first);
    $delimiter = detectarDelimiterCsv($first);
    $rows[] = array_map('convertirUtf8Seguro', str_getcsv($first, $delimiter));

    while (($line = fgets($fh)) !== false) {
        $line = convertirUtf8Seguro($line);
        $rows[] = array_map('convertirUtf8Seguro', str_getcsv($line, $delimiter));
    }
    fclose($fh);
    return $rows;
}

function xlsxColumnIndex($cellRef) {
    preg_match('/^([A-Z]+)/i', $cellRef, $m);
    $letters = strtoupper($m[1] ?? 'A');
    $num = 0;
    for ($i = 0; $i < strlen($letters); $i++) {
        $num = $num * 26 + (ord($letters[$i]) - ord('A') + 1);
    }
    return $num - 1;
}

function leerXlsxContadores($path) {
    $rows = [];
    if (!class_exists('ZipArchive')) return $rows;

    $zip = new ZipArchive();
    if ($zip->open($path) !== true) return $rows;

    $shared = [];
    $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($sharedXml !== false) {
        $sx = @simplexml_load_string($sharedXml);
        if ($sx) {
            foreach ($sx->si as $si) {
                $txt = '';
                if (isset($si->t)) {
                    $txt = (string)$si->t;
                } elseif (isset($si->r)) {
                    foreach ($si->r as $r) $txt .= (string)$r->t;
                }
                $shared[] = $txt;
            }
        }
    }

    $sheetName = 'xl/worksheets/sheet1.xml';
    $workbook = $zip->getFromName('xl/workbook.xml');
    $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
    if ($workbook !== false && $rels !== false) {
        $wb = @simplexml_load_string($workbook);
        $rs = @simplexml_load_string($rels);
        if ($wb && $rs) {
            $wb->registerXPathNamespace('main', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $sheets = $wb->xpath('//main:sheets/main:sheet');
            if ($sheets && isset($sheets[0])) {
                $rid = (string)$sheets[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                foreach ($rs->Relationship as $rel) {
                    if ((string)$rel['Id'] === $rid) {
                        $target = (string)$rel['Target'];
                        $sheetName = 'xl/' . ltrim($target, '/');
                        break;
                    }
                }
            }
        }
    }

    $sheetXml = $zip->getFromName($sheetName);
    if ($sheetXml === false) {
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    }
    if ($sheetXml === false) {
        $zip->close();
        return $rows;
    }

    $sx = @simplexml_load_string($sheetXml);
    if (!$sx) {
        $zip->close();
        return $rows;
    }

    foreach ($sx->sheetData->row as $row) {
        $arr = [];
        foreach ($row->c as $c) {
            $ref = (string)$c['r'];
            $idx = xlsxColumnIndex($ref);
            $type = (string)$c['t'];
            $val = '';

            if ($type === 's') {
                $si = (int)$c->v;
                $val = $shared[$si] ?? '';
            } elseif ($type === 'inlineStr') {
                $val = (string)$c->is->t;
            } else {
                $val = (string)$c->v;
            }
            $arr[$idx] = convertirUtf8Seguro($val);
        }
        if ($arr) {
            ksort($arr);
            $max = max(array_keys($arr));
            $line = [];
            for ($i = 0; $i <= $max; $i++) $line[] = $arr[$i] ?? '';
            $rows[] = $line;
        }
    }

    $zip->close();
    return $rows;
}

/*
   EL DETALLE DE DIMACOFI EN PDF

   Se pasa a texto con pdftotext en modo "-table", que es el que deja cada
   maquina en una sola linea:

     1966579  G987X640927  MP 501  0  31/08/2026  452692  30/09/2026  456900  Copias B/N  0  4208  4208  .0113  44183  STA ROSA...
     HH       serie        modelo  cargo  fecha ant. lect. ant.  fecha act. LECT. ACTUAL  tipo  credito reales FACTURADAS tarifa MONTO direccion

   La fecha actual a veces viene en blanco, asi que no se cuenta por posicion:
   la lectura actual es el ultimo numero ANTES de "Copias B/N", y despues de ese
   rotulo vienen siempre credito, copias reales, copias facturadas, tarifa y
   monto, en ese orden.

   Devuelve las mismas filas que leerCsvContadores (encabezado y datos), con
   los nombres de columna que ya reconoce la carga. En $resumen deja lo que el
   PDF dice de si mismo —numero de factura, totales— para comprobar la lectura.
*/
function textoPdfContadores(string $ruta, string $modo = '-table'): string {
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

function leerPdfContadores($path, &$resumen = null) {
    $resumen = [
        'factura' => '', 'tipo_cambio' => null, 'cantidad_hh' => null,
        'copias_doc' => null, 'monto_doc' => null,
        'maquinas' => 0, 'copias' => 0, 'monto' => 0, 'color' => 0,
    ];

    $texto = textoPdfContadores($path, '-table');
    if (trim($texto) === '') return [];

    /* Lo que el documento dice de si mismo, del encabezado y de TOTALES. */
    if (preg_match('/Numero\s+Factura:\s*(\d+)/iu', $texto, $m)) $resumen['factura'] = $m[1];
    if (preg_match('/Tipo\s+Cambio:\s*([\d.,]+)/iu', $texto, $m)) $resumen['tipo_cambio'] = (float)str_replace(',', '.', $m[1]);
    if (preg_match('/Cantidad\s+HH:\s*(\d+)/iu', $texto, $m)) $resumen['cantidad_hh'] = (int)$m[1];
    if (preg_match('/Copias\s+Fact\.\s*BN:\s*([\d.]+)/iu', $texto, $m)) $resumen['copias_doc'] = (int)str_replace('.', '', $m[1]);
    /* El monto de TOTALES es la suma de las filas; el del encabezado ("Monto
       Pesos") se calcula sobre el total de copias y puede diferir en un peso
       por redondeo. Se prefiere el de TOTALES. */
    if (preg_match('/TOTALES.*?Copias\s+B\/N\s+([\d.]+)\s+([\d.]+)/isu', $texto, $m)) {
        $resumen['monto_doc'] = (int)str_replace('.', '', $m[2]);
    } elseif (preg_match('/Monto\s+Pesos:\s*([\d.]+)/iu', $texto, $m)) {
        $resumen['monto_doc'] = (int)str_replace('.', '', $m[1]);
    }

    $filas = [['HH', 'Lectura Actual BN', 'Copias BN', 'Valor Pesos BN', 'Tipo Cambio', 'Tarifa BN']];

    foreach (preg_split('/\r?\n/', $texto) as $linea) {
        /* Las de color se cuentan para avisar: la carga es solo de blanco y negro. */
        if (preg_match('/^\s*\d{6,8}\s+\S+.*\bCopias\s+Color\b/iu', $linea)) { $resumen['color']++; continue; }
        if (!preg_match('/^\s*(\d{6,8})\s+(\S+)\s+(.*?)\s+Copias\s+B\/N\s+(.*)$/iu', $linea, $m)) continue;

        $hh = $m[1];
        $antes = $m[3];
        $despues = $m[4];

        /* La lectura actual: el ultimo numero entero antes de "Copias B/N" (las
           fechas tienen barras y no cuentan). */
        preg_match_all('/(?<![\d\/.])(\d+)(?![\d\/.])/', $antes, $nAntes);
        if (!$nAntes[1]) continue;
        $lectura = end($nAntes[1]);

        /* Despues del rotulo: credito, copias reales, copias facturadas, tarifa
           (la unica con decimales) y monto. Lo que sigue es la direccion. */
        preg_match_all('/(?<![\w\/])(\d*\.\d+|\d+)(?![\w\/])/', $despues, $nDespues);
        $v = $nDespues[1];
        $iTarifa = null;
        foreach ($v as $i => $x) { if (strpos($x, '.') !== false) { $iTarifa = $i; break; } }
        if ($iTarifa === null || $iTarifa < 3 || !isset($v[$iTarifa + 1])) continue;

        $facturadas = (int)$v[$iTarifa - 1];
        $tarifa = (float)$v[$iTarifa];
        $monto = (int)$v[$iTarifa + 1];

        $filas[] = [
            $hh,
            $lectura,
            (string)$facturadas,
            (string)$monto,
            $resumen['tipo_cambio'] !== null ? (string)$resumen['tipo_cambio'] : '',
            (string)$tarifa,
        ];
        $resumen['maquinas']++;
        $resumen['copias'] += $facturadas;
        $resumen['monto'] += $monto;
    }

    return count($filas) > 1 ? $filas : [];
}

function buscarIndiceColumna($headers, $aliases) {
    $headersNorm = array_map('normalizarHeaderContador', $headers);
    foreach ($headersNorm as $idx => $h) {
        foreach ($aliases as $alias) {
            if ($h === normalizarHeaderContador($alias)) return $idx;
        }
    }
    foreach ($headersNorm as $idx => $h) {
        foreach ($aliases as $alias) {
            $a = normalizarHeaderContador($alias);
            if ($a !== '' && strpos($h, $a) !== false) return $idx;
        }
    }
    return null;
}

function obtenerContadorAnterior(PDO $pdo, $hh, $mes, $anio) {
    $mesAnt = $mes - 1;
    $anioAnt = $anio;
    if ($mesAnt <= 0) {
        $mesAnt = 12;
        $anioAnt--;
    }

    try {
        $stmt = $pdo->prepare("SELECT copias_total FROM historial_contadores WHERE hh = ? AND anio = ? AND (mes = ? OR mes = ?) ORDER BY id DESC LIMIT 1");
        $stmt->execute([$hh, $anioAnt, $mesAnt, str_pad((string)$mesAnt, 2, '0', STR_PAD_LEFT)]);
        $valor = $stmt->fetchColumn();
        return ($valor !== false && $valor !== null && $valor !== '') ? (int)$valor : null;
    } catch (Throwable $e) {
        return null;
    }
}

/*
   Guarda la lectura del mes.

   $copiasDelArchivo y $costoDelArchivo vienen de la prefactura de Dimacofi, que
   trae "Copias BN" y "Valor Pesos BN". Si el archivo los trae, se usan tal cual;
   si no, las copias se calculan restando el contador anterior y el costo se deja
   como estaba. Antes esto grababa siempre costo_mes = 0, y por eso el comprobante
   salía sin costos desde abril.
*/
function guardarContadorMensual(PDO $pdo, $hh, $contador, $mes, $anio, $copiasDelArchivo = null, $costoDelArchivo = null) {
    $anterior = obtenerContadorAnterior($pdo, $hh, $mes, $anio);
    $copiasMes = ($copiasDelArchivo !== null)
        ? max(0, (int)$copiasDelArchivo)
        : (($anterior !== null && $contador >= $anterior) ? ($contador - $anterior) : 0);

    $stmtExiste = $pdo->prepare("SELECT id FROM historial_contadores WHERE hh = ? AND anio = ? AND (mes = ? OR mes = ?) ORDER BY id DESC LIMIT 1");
    $stmtExiste->execute([$hh, $anio, $mes, str_pad((string)$mes, 2, '0', STR_PAD_LEFT)]);
    $id = $stmtExiste->fetchColumn();

    $costo = ($costoDelArchivo !== null) ? max(0, (int)round((float)$costoDelArchivo)) : null;

    if ($id) {
        /* El costo solo se toca si el archivo lo trae: así una carga sin la columna
           no borra el costo que ya estaba guardado. */
        if ($costo !== null) {
            $stmt = $pdo->prepare("UPDATE historial_contadores SET mes=?, anio=?, copias_total=?, copias_mes=?, costo_mes=?, fecha_registro=NOW() WHERE id=?");
            $stmt->execute([$mes, $anio, $contador, $copiasMes, $costo, $id]);
        } else {
            $stmt = $pdo->prepare("UPDATE historial_contadores SET mes=?, anio=?, copias_total=?, copias_mes=?, fecha_registro=NOW() WHERE id=?");
            $stmt->execute([$mes, $anio, $contador, $copiasMes, $id]);
        }
        $accion = 'actualizado';
    } else {
        $stmt = $pdo->prepare("INSERT INTO historial_contadores (hh, mes, anio, copias_total, copias_mes, costo_mes, fecha_registro) VALUES (?, ?, ?, ?, ?, ?, NOW())");
        $stmt->execute([$hh, $mes, $anio, $contador, $copiasMes, $costo ?? 0]);
        $accion = 'insertado';
    }

    if (columnaExisteContador($pdo, 'impresoras', 'ultimo_contador')) {
        try {
            $stmtImp = $pdo->prepare("UPDATE impresoras SET ultimo_contador = ? WHERE hh = ?");
            $stmtImp->execute([$contador, $hh]);
        } catch (Throwable $e) {
            // No bloquea la carga mensual.
        }
    }

    return [$accion, $copiasMes, $anterior, $costo];
}

if (isset($_GET['plantilla'])) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="plantilla_contadores.csv"');
    echo "\xEF\xBB\xBF";
    echo "HH;Lectura Actual BN\n";
    exit;
}

$mensaje_carga = '';
$tipo_mensaje = 'info';
$resumen_carga = [
    'procesadas' => 0,
    'insertadas' => 0,
    'actualizadas' => 0,
    'sin_hh' => 0,
    'sin_contador' => 0,
    'hh_no_encontrado' => 0,
    'errores' => 0
];
$detalle_carga = [];
/* De qué columna del archivo salió cada dato. Se llena al cargar y se muestra en
   el resultado, para poder comprobarlo contra la factura. */
$columnas_reconocidas = [];

/* Sin mes elegido se abre en el último mes que tiene contadores cargados: el mes
   en curso todavía no los tiene y se vería todo "sin lectura". */
$ultimoCargadoInicio = (!isset($_GET['mes']) && !isset($_GET['anio'])) ? ultimoPeriodoCargadoContadores($pdo) : null;
$mes_actual_str = isset($_GET['mes']) ? str_pad((string)intval($_GET['mes']), 2, '0', STR_PAD_LEFT)
                : ($ultimoCargadoInicio ? str_pad((string)$ultimoCargadoInicio['mes'], 2, '0', STR_PAD_LEFT) : date('m'));
if (!isset($meses[$mes_actual_str])) $mes_actual_str = date('m');
$anio_actual = isset($_GET['anio']) ? intval($_GET['anio']) : ($ultimoCargadoInicio ? $ultimoCargadoInicio['anio'] : intval(date('Y')));
$hh_filtro = isset($_GET['hh']) ? trim($_GET['hh']) : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'subir_contadores') {
    $mes_post = intval($_POST['mes_carga'] ?? 0);
    $anio_post = intval($_POST['anio_carga'] ?? date('Y'));

    if ($mes_post < 1 || $mes_post > 12) {
        $mensaje_carga = 'Mes de carga inválido.';
        $tipo_mensaje = 'bad';
    } elseif (!isset($_FILES['archivo_contadores']) || ($_FILES['archivo_contadores']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $mensaje_carga = 'Debes seleccionar un archivo CSV o Excel.';
        $tipo_mensaje = 'bad';
    } else {
        $tmp = $_FILES['archivo_contadores']['tmp_name'];
        $nombreArchivo = $_FILES['archivo_contadores']['name'] ?? '';
        $ext = strtolower(pathinfo($nombreArchivo, PATHINFO_EXTENSION));

        if ($ext === 'csv' || $ext === 'txt') {
            $rows = leerCsvContadores($tmp);
        } elseif ($ext === 'xlsx') {
            $rows = leerXlsxContadores($tmp);
        } elseif ($ext === 'pdf') {
            /* El detalle de Dimacofi en PDF: se convierte a las mismas columnas
               que el Excel, y de ahi en adelante la carga es la misma. */
            $rows = leerPdfContadores($tmp, $resumenPdf);
            if (!$rows) {
                $mensaje_carga = 'No pude leer las máquinas del PDF. Revisa que sea el detalle de la factura de Dimacofi (el que trae HH, lectura actual, copias y monto).';
                $tipo_mensaje = 'bad';
            }
        } else {
            $rows = [];
            $mensaje_carga = 'Formato no permitido. Usa CSV, XLSX o el PDF de Dimacofi.';
            $tipo_mensaje = 'bad';
        }

        if ($tipo_mensaje !== 'bad') {
            if (count($rows) < 2) {
                $mensaje_carga = 'El archivo no tiene datos para cargar.';
                $tipo_mensaje = 'bad';
            } else {
                $headers = array_shift($rows);
                $idxHH = buscarIndiceColumna($headers, [
                    'HH',
                    'N HH',
                    'N° HH',
                    'Numero HH',
                    'Número HH',
                    'Codigo HH',
                    'Código HH'
                ]);
                $idxLectura = buscarIndiceColumna($headers, [
                    'Lectura Actual BN',
                    'Lectura actual B/N',
                    'Lectura actual Blanco Negro',
                    'Lectura BN',
                    'Contador BN',
                    'Contador',
                    'Copias total',
                    'copias_total'
                ]);

                /*
                   Columnas de la prefactura de Dimacofi. No son obligatorias: si el
                   archivo es la plantilla simple (HH y lectura), quedan en null y todo
                   funciona como antes.
                */
                $idxCopiasBN = buscarIndiceColumna($headers, [
                    'Copias BN',
                    'Copias B/N',
                    'Copias Blanco Negro',
                    'Copias mes',
                    'copias_mes'
                ]);
                $idxCostoBN = buscarIndiceColumna($headers, [
                    'Valor Pesos BN',
                    'Valor Pesos B/N',
                    'Valor pesos',
                    'Costo mes',
                    'costo_mes'
                ]);
                /* Estas dos se detectan solo para mostrarlas en el informe de columnas.
                   El costo NO se calcula con ellas: sale del "Valor Pesos BN" de la
                   factura, que es el peso exacto cobrado. */
                $idxValorBN = buscarIndiceColumna($headers, ['Valor BN', 'Valor B/N']);
                $idxTipoCambio = buscarIndiceColumna($headers, ['Tipo Cambio', 'Tipo de cambio']);
                $idxTarifaBN = buscarIndiceColumna($headers, ['Tarifa BN', 'Tarifa B/N', 'Tarifa UF']);

                /*
                   Qué columna del archivo terminó usando para cada dato. Se muestra
                   arriba del resultado para poder comprobarlo contra la factura, en vez
                   de tener que confiar en que el sistema leyó la correcta.
                */
                $columnas_reconocidas = [];
                foreach ([
                    'HH de la máquina'  => $idxHH,
                    'Contador (lectura actual)' => $idxLectura,
                    'Copias del mes'    => $idxCopiasBN,
                    'Costo del mes'     => $idxCostoBN,
                    'Valor sin convertir (no se usa)' => $idxValorBN,
                    'Tipo de cambio (no se usa)'     => $idxTipoCambio,
                ] as $queDato => $indice) {
                    if ($indice === null) continue;
                    $letra = '';
                    $n = $indice;
                    do { $letra = chr(65 + ($n % 26)) . $letra; $n = intdiv($n, 26) - 1; } while ($n >= 0);
                    $columnas_reconocidas[] = [
                        'dato' => $queDato,
                        'columna' => $letra,
                        'titulo' => trim((string)($headers[$indice] ?? '')),
                    ];
                }

                if ($idxHH === null || $idxLectura === null) {
                    $mensaje_carga = 'No encontré las columnas necesarias. El sistema busca HH y Lectura Actual BN. Columnas encontradas: ' . implode(', ', array_map('trim', $headers));
                    $tipo_mensaje = 'bad';
                } else {
                    $stmtImpExiste = $pdo->prepare("SELECT COUNT(*) FROM impresoras WHERE hh = ?");
                    $costosLeidos = 0;
                    $copiasLeidas = 0;
                    /* El tipo de cambio y la tarifa del mes que se está cargando. Vienen
                       repetidos en todas las filas de la factura, así que basta el primero
                       que traiga número. */
                    $tipoCambioMes = null;
                    $tarifaMes = null;
                    foreach ($rows as $n => $row) {
                        if ($tipoCambioMes === null && $idxTipoCambio !== null) {
                            $v = normalizarDecimalContador($row[$idxTipoCambio] ?? '');
                            if ($v !== null && $v > 0) $tipoCambioMes = $v;
                        }
                        if ($tarifaMes === null && $idxTarifaBN !== null) {
                            $v = normalizarDecimalContador($row[$idxTarifaBN] ?? '');
                            if ($v !== null && $v > 0) $tarifaMes = $v;
                        }
                        $hh = normalizarHHContador($row[$idxHH] ?? '');
                        $contador = normalizarNumeroContador($row[$idxLectura] ?? '');

                        /* Las copias y el costo del mes, si la prefactura los trae. */
                        $copiasArchivo = ($idxCopiasBN !== null) ? normalizarNumeroContador($row[$idxCopiasBN] ?? '') : null;
                        $costoArchivo = ($idxCostoBN !== null) ? normalizarNumeroContador($row[$idxCostoBN] ?? '') : null;

                        /*
                           El costo se toma TAL CUAL viene en la factura, de la columna
                           "Valor Pesos BN". No se calcula con el valor y el tipo de
                           cambio, aunque esas columnas vengan: lo que importa es el peso
                           exacto que cobraron ese mes, y no siempre cobran lo mismo. Si la
                           factura no trae ese número, el costo no se inventa: queda como
                           estaba y se avisa.
                        */

                        if ($copiasArchivo !== null) $copiasLeidas++;
                        if ($costoArchivo !== null && $costoArchivo > 0) $costosLeidos++;

                        if ($hh === '') {
                            $resumen_carga['sin_hh']++;
                            continue;
                        }
                        if ($contador === null) {
                            $resumen_carga['sin_contador']++;
                            $detalle_carga[] = ['estado' => 'omitido', 'hh' => $hh, 'contador' => '', 'msg' => 'Sin contador válido'];
                            continue;
                        }

                        try {
                            $stmtImpExiste->execute([$hh]);
                            $existeImp = (int)$stmtImpExiste->fetchColumn() > 0;
                            if (!$existeImp) $resumen_carga['hh_no_encontrado']++;

                            [$accion, $copiasMes, $anterior, $costoGuardado] = guardarContadorMensual(
                                $pdo, $hh, $contador, $mes_post, $anio_post, $copiasArchivo, $costoArchivo
                            );
                            $resumen_carga['procesadas']++;
                            if ($accion === 'insertado') $resumen_carga['insertadas']++;
                            if ($accion === 'actualizado') $resumen_carga['actualizadas']++;

                            $avisoFila = $existeImp ? 'OK' : 'HH no existe en maestro impresoras, pero se guardó historial';
                            if ($costoGuardado !== null && $costoGuardado > 0) {
                                $avisoFila .= ' · costo $' . number_format($costoGuardado, 0, ',', '.');
                            }

                            $detalle_carga[] = [
                                'estado' => $accion,
                                'hh' => $hh,
                                'contador' => $contador,
                                'copias_mes' => $copiasMes,
                                'msg' => $avisoFila
                            ];
                        } catch (Throwable $e) {
                            $resumen_carga['errores']++;
                            $detalle_carga[] = ['estado' => 'error', 'hh' => $hh, 'contador' => $contador, 'msg' => $e->getMessage()];
                        }
                    }

                    /* Los valores de referencia quedan guardados para ESE mes, que es el
                       que están cobrando. */
                    $valores_del_mes = guardarValoresPeriodo($pdo, $mes_post, $anio_post, $tipoCambioMes, $tarifaMes);

                    $mes_actual_str = str_pad((string)$mes_post, 2, '0', STR_PAD_LEFT);
                    $anio_actual = $anio_post;
                    $hh_filtro = '';
                    $tipo_mensaje = $resumen_carga['errores'] > 0 ? 'warn' : 'ok';
                    $mensaje_carga = 'Carga finalizada para ' . ($meses[$mes_actual_str] ?? $mes_actual_str) . ' ' . $anio_actual . '.';

                    /* Se dice si el archivo era la prefactura, para que se note que
                       esta vez sí entraron los costos. */
                    if ($costosLeidos > 0) {
                        $mensaje_carga .= ' El archivo traía los valores de la prefactura: se guardó el costo de '
                                        . $costosLeidos . ' máquina(s)';
                        if ($copiasLeidas > 0) $mensaje_carga .= ' y las copias del mes tal como venían en el archivo';
                        $mensaje_carga .= '.';
                    } elseif ($idxCostoBN !== null || $idxValorBN !== null) {
                        $mensaje_carga .= ' Encontré la columna del valor, pero venía en cero en todas las filas: el costo quedó como estaba.';
                    } else {
                        $mensaje_carga .= ' El archivo no traía columna de valor, así que el costo no se tocó. '
                                        . 'Si subes la prefactura de Dimacofi, se carga solo.';
                    }

                    /* Si vino en PDF, lo leido se compara con los totales que trae el
                       mismo documento: es la unica forma de saber que se leyo bien. */
                    if (!empty($resumenPdf) && $resumenPdf['maquinas'] > 0) {
                        $calzaCopias = $resumenPdf['copias_doc'] === null || $resumenPdf['copias_doc'] === $resumenPdf['copias'];
                        $calzaMonto  = $resumenPdf['monto_doc'] === null || abs($resumenPdf['monto_doc'] - $resumenPdf['monto']) <= 1;
                        $calzaHH     = $resumenPdf['cantidad_hh'] === null || $resumenPdf['cantidad_hh'] === $resumenPdf['maquinas'];
                        $mensaje_carga .= ' PDF de Dimacofi' . ($resumenPdf['factura'] !== '' ? ' (factura ' . $resumenPdf['factura'] . ')' : '')
                            . ': ' . $resumenPdf['maquinas'] . ' máquinas, ' . number_format($resumenPdf['copias'], 0, ',', '.') . ' copias, $'
                            . number_format($resumenPdf['monto'], 0, ',', '.') . '.';
                        if ($calzaCopias && $calzaMonto && $calzaHH) {
                            $mensaje_carga .= ' Calza con los totales del documento.';
                        } else {
                            $tipo_mensaje = 'warn';
                            $mensaje_carga .= ' OJO, NO calza con lo que dice el documento:'
                                . (!$calzaHH ? ' trae ' . $resumenPdf['cantidad_hh'] . ' HH;' : '')
                                . (!$calzaCopias ? ' dice ' . number_format($resumenPdf['copias_doc'], 0, ',', '.') . ' copias;' : '')
                                . (!$calzaMonto ? ' dice $' . number_format($resumenPdf['monto_doc'], 0, ',', '.') . ';' : '')
                                . ' revisa el detalle antes de sacar el comprobante.';
                        }
                        if ($resumenPdf['color'] > 0) {
                            $mensaje_carga .= ' El PDF trae ' . $resumenPdf['color'] . ' línea(s) de copias color, que esta carga no toma.';
                        }
                    }

                    if ($valores_del_mes) {
                        $mensaje_carga .= ' Valores de ' . ($meses[$mes_actual_str] ?? $mes_actual_str) . ': '
                            . 'tipo de cambio ' . number_format((float)$valores_del_mes['tipo_cambio'], 2, ',', '.')
                            . ', tarifa UF ' . rtrim(rtrim(number_format((float)$valores_del_mes['tarifa_uf'], 6, ',', '.'), '0'), ',')
                            . ($valores_del_mes['valor_hoja'] !== null
                                ? ', valor hoja $' . number_format((float)$valores_del_mes['valor_hoja'], 2, ',', '.')
                                : '')
                            . '.';
                    }
                }
            }
        }
    }
}

$mes_actual_int = intval($mes_actual_str);

try {
    $stmtAnios = $pdo->query("SELECT DISTINCT anio FROM historial_contadores ORDER BY anio DESC");
    $anios = $stmtAnios->fetchAll(PDO::FETCH_COLUMN);
    $anioAhora = intval(date('Y'));
    foreach (range($anioAhora + 1, 2024) as $a) {
        if (!in_array($a, $anios)) $anios[] = $a;
    }
    if (!in_array($anio_actual, array_map('intval', $anios))) $anios[] = $anio_actual;
    rsort($anios);
} catch (PDOException $e) {
    $anios = range(intval(date('Y')) + 1, 2024);
}


function periodosComparacionContadores($mes, $anio, $cantidad = 6) {
    global $meses;
    $fecha = DateTime::createFromFormat('!Y-n-j', intval($anio) . '-' . intval($mes) . '-1');
    if (!$fecha) $fecha = new DateTime(date('Y-m-01'));
    $fecha->modify('-' . ($cantidad - 1) . ' months');

    $periodos = [];
    for ($i = 0; $i < $cantidad; $i++) {
        $mInt = intval($fecha->format('n'));
        $mStr = str_pad((string)$mInt, 2, '0', STR_PAD_LEFT);
        $aInt = intval($fecha->format('Y'));
        $periodos[] = [
            'mes_int' => $mInt,
            'mes_str' => $mStr,
            'anio' => $aInt,
            'key' => $aInt . '-' . $mStr,
            'label' => ($meses[$mStr] ?? $mStr) . ' ' . $aInt
        ];
        $fecha->modify('+1 month');
    }
    return $periodos;
}

if (isset($_GET['exportar_6m'])) {
    $periodos_export = periodosComparacionContadores($mes_actual_int, $anio_actual, 6);

    $joinParts = [];
    $paramsExport = [];
    foreach ($periodos_export as $idx => $p) {
        $joinParts[] = "(hc.anio = :anio_$idx AND (hc.mes = :mes_int_$idx OR hc.mes = :mes_str_$idx))";
        $paramsExport[":anio_$idx"] = $p['anio'];
        $paramsExport[":mes_int_$idx"] = $p['mes_int'];
        $paramsExport[":mes_str_$idx"] = $p['mes_str'];
    }

    $sqlExport = "
        SELECT
            i.sucursal,
            i.ubicacion_fisica,
            i.hh,
            i.ip,
            i.tipo_uso,
            hc.mes,
            hc.anio,
            hc.copias_total,
            hc.copias_mes
        FROM impresoras i
        LEFT JOIN historial_contadores hc
            ON i.hh COLLATE utf8mb4_general_ci = hc.hh COLLATE utf8mb4_general_ci
            AND (" . implode(' OR ', $joinParts) . ")
    ";

    if ($hh_filtro !== '') {
        $sqlExport .= " WHERE (
            i.hh COLLATE utf8mb4_general_ci LIKE :hh_export_1
            OR COALESCE(i.sucursal, '') COLLATE utf8mb4_general_ci LIKE :hh_export_2
            OR COALESCE(i.ubicacion_fisica, '') COLLATE utf8mb4_general_ci LIKE :hh_export_3
            OR COALESCE(i.ip, '') COLLATE utf8mb4_general_ci LIKE :hh_export_4
            OR COALESCE(i.tipo_uso, '') COLLATE utf8mb4_general_ci LIKE :hh_export_5
        )";
        $busquedaExport = '%' . $hh_filtro . '%';
        $paramsExport[':hh_export_1'] = $busquedaExport;
        $paramsExport[':hh_export_2'] = $busquedaExport;
        $paramsExport[':hh_export_3'] = $busquedaExport;
        $paramsExport[':hh_export_4'] = $busquedaExport;
        $paramsExport[':hh_export_5'] = $busquedaExport;
    }

    $sqlExport .= " ORDER BY i.sucursal ASC, i.ubicacion_fisica ASC, i.hh ASC, hc.anio ASC, CAST(hc.mes AS UNSIGNED) ASC";

    $stmtExport = $pdo->prepare($sqlExport);
    $stmtExport->execute($paramsExport);
    $rowsExport = $stmtExport->fetchAll(PDO::FETCH_ASSOC);

    $data = [];
    foreach ($rowsExport as $r) {
        $hh = trim((string)($r['hh'] ?? ''));
        if ($hh === '') continue;
        if (!isset($data[$hh])) {
            $data[$hh] = [
                'sucursal' => $r['sucursal'] ?? '',
                'ubicacion_fisica' => $r['ubicacion_fisica'] ?? '',
                'hh' => $hh,
                'ip' => $r['ip'] ?? '',
                'tipo_uso' => $r['tipo_uso'] ?? '',
                'lecturas' => []
            ];
        }
        if (($r['anio'] ?? '') !== '' && ($r['mes'] ?? '') !== '') {
            $m = str_pad((string)intval($r['mes']), 2, '0', STR_PAD_LEFT);
            $key = intval($r['anio']) . '-' . $m;
            $data[$hh]['lecturas'][$key] = [
                'contador' => $r['copias_total'],
                'copias_mes' => $r['copias_mes']
            ];
        }
    }

    $filename = 'comparativo_contadores_ultimos_6_meses_' . date('Y-m-d_H-i') . '.xls';
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    echo "\xEF\xBB\xBF";
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8">';
    echo '<style>
        table{border-collapse:collapse;font-family:Arial,Helvetica,sans-serif;font-size:11px;}
        th{background:#111;color:#ffc107;font-weight:900;text-transform:uppercase;border:1px solid #555;padding:6px;}
        td{border:1px solid #ccc;padding:5px;mso-number-format:"\\@";}
        .title{font-size:18px;font-weight:900;margin-bottom:4px;}
        .meta{font-size:12px;margin-bottom:12px;color:#444;}
        .num{text-align:right;font-weight:700;}
        .branch{font-weight:900;}
        .loc{color:#555;}
        .total{background:#fff8df;font-weight:900;}
        .empty{color:#999;}
    </style></head><body>';

    $desde = $periodos_export[0]['label'] ?? '';
    $hasta = $periodos_export[count($periodos_export)-1]['label'] ?? '';
    echo '<div class="title">Comparativo contadores últimos 6 meses</div>';
    echo '<div class="meta">Periodo: ' . h($desde) . ' a ' . h($hasta) . ' · Exportado: ' . h(date('d-m-Y H:i')) . ' · Total máquinas: ' . count($data) . '</div>';
    echo '<table><thead><tr>';
    echo '<th>Sucursal</th><th>Ubicación</th><th>HH</th><th>Tipo</th><th>IP</th>';
    foreach ($periodos_export as $p) {
        echo '<th>' . h($p['label']) . '<br>Contador</th>';
        echo '<th>' . h($p['label']) . '<br>Copias mes</th>';
    }
    echo '<th>Total copias 6m</th><th>Promedio mensual</th><th>Variación contador</th>';
    echo '</tr></thead><tbody>';

    foreach ($data as $row) {
        $totalCopiasMes = 0;
        $mesesConCopias = 0;
        $primerContador = null;
        $ultimoContador = null;

        foreach ($periodos_export as $p) {
            $lect = $row['lecturas'][$p['key']] ?? null;
            if ($lect && $lect['contador'] !== null && $lect['contador'] !== '') {
                $contador = (int)$lect['contador'];
                if ($primerContador === null) $primerContador = $contador;
                $ultimoContador = $contador;
            }
            if ($lect && $lect['copias_mes'] !== null && $lect['copias_mes'] !== '') {
                $copiasMes = (int)$lect['copias_mes'];
                $totalCopiasMes += $copiasMes;
                $mesesConCopias++;
            }
        }
        $promedio = $mesesConCopias > 0 ? round($totalCopiasMes / $mesesConCopias) : 0;
        $variacion = ($primerContador !== null && $ultimoContador !== null && $ultimoContador >= $primerContador) ? ($ultimoContador - $primerContador) : '';

        echo '<tr>';
        echo '<td class="branch">' . h($row['sucursal']) . '</td>';
        echo '<td class="loc">' . h($row['ubicacion_fisica']) . '</td>';
        echo '<td>' . h($row['hh']) . '</td>';
        echo '<td>' . h($row['tipo_uso']) . '</td>';
        echo '<td>' . h($row['ip'] ?: 'N/A') . '</td>';
        foreach ($periodos_export as $p) {
            $lect = $row['lecturas'][$p['key']] ?? null;
            $contadorTxt = ($lect && $lect['contador'] !== null && $lect['contador'] !== '') ? number_format((int)$lect['contador'], 0, ',', '.') : '-';
            $copiasTxt = ($lect && $lect['copias_mes'] !== null && $lect['copias_mes'] !== '') ? number_format((int)$lect['copias_mes'], 0, ',', '.') : '-';
            echo '<td class="num' . ($contadorTxt === '-' ? ' empty' : '') . '">' . h($contadorTxt) . '</td>';
            echo '<td class="num' . ($copiasTxt === '-' ? ' empty' : '') . '">' . h($copiasTxt) . '</td>';
        }
        echo '<td class="num total">' . number_format($totalCopiasMes, 0, ',', '.') . '</td>';
        echo '<td class="num total">' . number_format($promedio, 0, ',', '.') . '</td>';
        echo '<td class="num total">' . ($variacion === '' ? '-' : number_format((int)$variacion, 0, ',', '.')) . '</td>';
        echo '</tr>';
    }

    echo '</tbody></table></body></html>';
    exit;
}

/*
   =========================================================
   LOS VALORES DE REFERENCIA DEL MES
   El tipo de cambio, la tarifa en UF y el valor de la hoja que resulta de
   multiplicarlos. Los tres vienen en la factura de Dimacofi y cambian mes a mes,
   así que se guardan por periodo: el de junio no sirve para julio.

   No se usan para calcular el costo —ese sale del "Valor Pesos BN" de la factura,
   tal cual—; se guardan para dejar por escrito con qué tarifa se facturó ese mes.
   =========================================================
*/
function asegurarTablaValoresPeriodo(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS contadores_periodo_valores (
            anio INT NOT NULL,
            mes INT NOT NULL,
            tipo_cambio DECIMAL(12,4) DEFAULT NULL,
            tarifa_uf DECIMAL(12,6) DEFAULT NULL,
            valor_hoja DECIMAL(12,4) DEFAULT NULL,
            actualizado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (anio, mes)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function guardarValoresPeriodo(PDO $pdo, int $mes, int $anio, ?float $tipoCambio, ?float $tarifaUf): ?array {
    if ($tipoCambio === null && $tarifaUf === null) return null;
    try {
        asegurarTablaValoresPeriodo($pdo);
        $valorHoja = ($tipoCambio !== null && $tarifaUf !== null) ? ($tipoCambio * $tarifaUf) : null;
        $pdo->prepare("
            INSERT INTO contadores_periodo_valores (anio, mes, tipo_cambio, tarifa_uf, valor_hoja)
            VALUES (?,?,?,?,?)
            ON DUPLICATE KEY UPDATE tipo_cambio = VALUES(tipo_cambio),
                                    tarifa_uf   = VALUES(tarifa_uf),
                                    valor_hoja  = VALUES(valor_hoja)
        ")->execute([$anio, $mes, $tipoCambio, $tarifaUf, $valorHoja]);
        return ['tipo_cambio' => $tipoCambio, 'tarifa_uf' => $tarifaUf, 'valor_hoja' => $valorHoja];
    } catch (Throwable $e) {
        return null;
    }
}

function leerValoresPeriodo(PDO $pdo, int $mes, int $anio): ?array {
    try {
        asegurarTablaValoresPeriodo($pdo);
        $st = $pdo->prepare("SELECT tipo_cambio, tarifa_uf, valor_hoja FROM contadores_periodo_valores WHERE anio = ? AND mes = ?");
        $st->execute([$anio, $mes]);
        $f = $st->fetch(PDO::FETCH_ASSOC);
        return $f ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/* El último mes que tiene lecturas cargadas. Lo usan el comprobante y la vista
   comparativa, para no quedar anclados al mes del calendario. */
function ultimoPeriodoCargadoContadores(PDO $pdo): ?array {
    try {
        $fila = $pdo->query("
            SELECT anio, CAST(mes AS UNSIGNED) AS mes
            FROM historial_contadores
            WHERE copias_total IS NOT NULL
            ORDER BY anio DESC, CAST(mes AS UNSIGNED) DESC
            LIMIT 1
        ")->fetch(PDO::FETCH_ASSOC);
        if (!$fila) return null;
        return ['mes' => intval($fila['mes']), 'anio' => intval($fila['anio'])];
    } catch (PDOException $e) {
        return null;
    }
}

/*
   =========================================================
   EL COMPROBANTE MENSUAL PARA DIMACOFI
   Es lo que hay que mandar cada mes: la comparación contra la facturación del mes
   anterior. Trae dos partes, las mismas dos que se armaban a mano en el Excel:

     1. RESUMEN POR SUCURSAL: las impresoras de cada sucursal sumadas en una línea,
        con las copias y el costo de cada mes, la diferencia entre los dos últimos
        meses y el total abajo.
     2. DETALLE POR IMPRESORA: una fila por máquina con copias total, copias del mes
        y costo del mes de cada periodo, que es de dónde sale el resumen.

   Termina en el último mes cargado, igual que la vista comparativa.
   =========================================================
*/
if (isset($_GET['comprobante'])) {
    $mesesComprobante = isset($_GET['meses']) ? max(2, min(6, intval($_GET['meses']))) : 2;
    $ultimoCargado = ultimoPeriodoCargadoContadores($pdo);
    $mesHasta  = $ultimoCargado['mes']  ?? intval(date('n'));
    $anioHasta = $ultimoCargado['anio'] ?? intval(date('Y'));

    /* Se puede pedir otro mes de corte con hasta=AAAA-MM, para sacar el comprobante
       de un mes viejo (por ejemplo el de marzo, que sí tiene los costos cargados). */
    if (isset($_GET['hasta']) && preg_match('/^(\d{4})-(\d{1,2})$/', trim((string)$_GET['hasta']), $mh)) {
        $anioPedido = intval($mh[1]);
        $mesPedido  = intval($mh[2]);
        if ($mesPedido >= 1 && $mesPedido <= 12) {
            $anioHasta = $anioPedido;
            $mesHasta  = $mesPedido;
        }
    }

    $periodosComp = periodosComparacionContadores($mesHasta, $anioHasta, $mesesComprobante);

    $joinC = [];
    $paramsC = [];
    foreach ($periodosComp as $idx => $p) {
        $joinC[] = "(hc.anio = :kanio_$idx AND (hc.mes = :kmes_i_$idx OR hc.mes = :kmes_s_$idx))";
        $paramsC[":kanio_$idx"]  = $p['anio'];
        $paramsC[":kmes_i_$idx"] = $p['mes_int'];
        $paramsC[":kmes_s_$idx"] = $p['mes_str'];
    }

    $stmtC = $pdo->prepare("
        SELECT i.sucursal, i.ubicacion_fisica, i.hh, i.ip, i.tipo_uso,
               hc.mes, hc.anio, hc.copias_total, hc.copias_mes, hc.costo_mes
        FROM impresoras i
        LEFT JOIN historial_contadores hc
            ON i.hh COLLATE utf8mb4_general_ci = hc.hh COLLATE utf8mb4_general_ci
            AND (" . implode(' OR ', $joinC) . ")
        ORDER BY i.sucursal ASC, i.ubicacion_fisica ASC, i.hh ASC
    ");
    $stmtC->execute($paramsC);

    $maquinas = [];
    $porSucursal = [];
    foreach ($stmtC->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $hh = trim((string)($r['hh'] ?? ''));
        if ($hh === '') continue;
        $suc = trim((string)($r['sucursal'] ?? '')) ?: 'Sin sucursal';

        if (!isset($maquinas[$hh])) {
            $maquinas[$hh] = [
                'sucursal' => $suc,
                'ubicacion_fisica' => trim((string)($r['ubicacion_fisica'] ?? '')),
                'hh' => $hh,
                'ip' => trim((string)($r['ip'] ?? '')),
                'tipo_uso' => trim((string)($r['tipo_uso'] ?? '')),
                'lecturas' => [],
            ];
        }
        if (($r['anio'] ?? '') !== '' && ($r['mes'] ?? '') !== '') {
            $clave = intval($r['anio']) . '-' . str_pad((string)intval($r['mes']), 2, '0', STR_PAD_LEFT);
            $maquinas[$hh]['lecturas'][$clave] = [
                'copias_total' => $r['copias_total'],
                'copias_mes'   => $r['copias_mes'],
                'costo_mes'    => $r['costo_mes'],
            ];

            /* El resumen: las máquinas de la sucursal sumadas. */
            if (!isset($porSucursal[$suc])) $porSucursal[$suc] = ['copias' => [], 'costo' => [], 'maquinas' => []];
            $porSucursal[$suc]['copias'][$clave] = ($porSucursal[$suc]['copias'][$clave] ?? 0) + intval($r['copias_mes']);
            $porSucursal[$suc]['costo'][$clave]  = ($porSucursal[$suc]['costo'][$clave] ?? 0) + intval($r['costo_mes']);
            $porSucursal[$suc]['maquinas'][$hh] = true;
        }
    }
    ksort($porSucursal, SORT_NATURAL | SORT_FLAG_CASE);

    $mesFin = $periodosComp[count($periodosComp) - 1];
    $mesAnterior = $periodosComp[count($periodosComp) - 2] ?? null;

    $nombreArchivo = 'comprobante_contadores_' . str_replace(' ', '_', mb_strtolower($mesFin['label'], 'UTF-8')) . '.xls';
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $nombreArchivo . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    echo "\xEF\xBB\xBF";
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>
        body{font-family:Arial,Helvetica,sans-serif;}
        table{border-collapse:collapse;font-size:11px;margin:0 0 26px;}
        th{background:#111;color:#ffc107;font-weight:900;text-transform:uppercase;border:1px solid #555;padding:6px;}
        th.mes{background:#000;text-align:center;}
        th.sub{background:#3c3c3c;font-size:10px;}
        td{border:1px solid #ccc;padding:5px;}
        td.num{text-align:right;font-weight:700;mso-number-format:"\\#\\,\\#\\#0";}
        /* El de arriba deja los numeros sin decimales, que es lo que se quiere
           para copias y pesos. Donde los decimales SON el dato —el recuadro de
           valores del periodo— el formato va escrito en la propia celda: Excel
           lee el CSS de forma muy basica y no respeta una regla de dos clases. */
        td.branch{font-weight:900;}
        td.loc{color:#555;}
        tr.total td{background:#fff8df;font-weight:900;border-top:2px solid #111;}
        /* El IVA va mas apagado y el total con IVA destacado: ese es el numero
           que hay que comparar contra la factura. */
        tr.total-iva td { font-weight: 700; background: #fffdf3; color: #6b5a20; }
        tr.total-con-iva td { font-weight: 900; background: #fff7d6; border-bottom: 2px solid #111; }
        .nota-cuadre { margin: 6px 0 18px; font-size: 11px; color: #444; line-height: 1.5; }
        .titulo{font-size:17px;font-weight:900;margin:0 0 4px;}
        .sub-titulo{font-size:14px;font-weight:900;margin:18px 0 6px;}
        .meta{font-size:11px;color:#444;margin:0 0 16px;}
        .sin{color:#999;}
        td.dif-sube{color:#8a6500;font-weight:900;text-align:right;}
        td.dif-baja{color:#15803d;font-weight:900;text-align:right;}
    </style></head><body>';

    echo '<div class="titulo">Comprobante de contadores &middot; ' . h($mesFin['label']) . '</div>';
    echo '<div class="meta">Comparaci&oacute;n con la facturaci&oacute;n anterior'
       . ($mesAnterior ? ' (' . h($mesAnterior['label']) . ' vs ' . h($mesFin['label']) . ')' : '')
       . ' &middot; Generado: ' . h(date('d-m-Y H:i'))
       . ' &middot; ' . count($porSucursal) . ' sucursal(es) &middot; ' . count($maquinas) . ' m&aacute;quinas</div>';

    /* ---------- LOS VALORES CON QUE SE FACTURÓ CADA MES ---------- */
    $hayTarifas = false;
    foreach ($periodosComp as $p) {
        if (leerValoresPeriodo($pdo, $p['mes_int'], $p['anio'])) { $hayTarifas = true; break; }
    }
    if ($hayTarifas) {
        echo '<div class="sub-titulo">Valores del periodo</div>';
        echo '<table><thead><tr><th>Mes</th><th>Tipo Cambio</th><th>Tarifa UF</th><th>Valor Hoja</th></tr></thead><tbody>';
        foreach ($periodosComp as $p) {
            $vp = leerValoresPeriodo($pdo, $p['mes_int'], $p['anio']);
            echo '<tr><td class="branch">' . h($p['label']) . '</td>';
            if ($vp) {
                /* Con la clase num a secas Excel los redondea al entero y la tarifa
                   UF sale como 0, que se lee como si no hubiera tarifa. */
                echo '<td class="num" style="mso-number-format:\#\,\#\#0\.00">' . ($vp['tipo_cambio'] !== null ? number_format((float)$vp['tipo_cambio'], 2, ',', '.') : '-') . '</td>';
                echo '<td class="num" style="mso-number-format:\#\,\#\#0\.0000">' . ($vp['tarifa_uf'] !== null ? rtrim(rtrim(number_format((float)$vp['tarifa_uf'], 6, ',', '.'), '0'), ',') : '-') . '</td>';
                echo '<td class="num" style="mso-number-format:\#\,\#\#0\.00">' . ($vp['valor_hoja'] !== null ? number_format((float)$vp['valor_hoja'], 2, ',', '.') : '-') . '</td>';
            } else {
                echo '<td class="num sin">-</td><td class="num sin">-</td><td class="num sin">-</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    /* ---------- 1. RESUMEN POR SUCURSAL ---------- */
    echo '<div class="sub-titulo">1. Resumen por sucursal</div>';
    echo '<table><thead><tr>';
    echo '<th rowspan="2">Sucursal</th><th rowspan="2">M&aacute;quinas</th>';
    foreach ($periodosComp as $p) echo '<th colspan="2" class="mes">' . h($p['label']) . '</th>';
    if ($mesAnterior) echo '<th rowspan="2">Diferencia copias</th>';
    echo '</tr><tr>';
    foreach ($periodosComp as $p) { echo '<th class="sub">Copias</th><th class="sub">Costo</th>'; }
    echo '</tr></thead><tbody>';

    $totalCopias = [];
    $totalCosto = [];
    foreach ($porSucursal as $suc => $datos) {
        echo '<tr><td class="branch">' . h($suc) . '</td>';
        echo '<td class="num">' . count($datos['maquinas']) . '</td>';
        foreach ($periodosComp as $p) {
            $c = $datos['copias'][$p['key']] ?? 0;
            $k = $datos['costo'][$p['key']] ?? 0;
            $totalCopias[$p['key']] = ($totalCopias[$p['key']] ?? 0) + $c;
            $totalCosto[$p['key']]  = ($totalCosto[$p['key']] ?? 0) + $k;
            echo '<td class="num">' . number_format($c, 0, ',', '.') . '</td>';
            echo '<td class="num">' . ($k > 0 ? number_format($k, 0, ',', '.') : '<span class="sin">-</span>') . '</td>';
        }
        if ($mesAnterior) {
            $dif = ($datos['copias'][$mesFin['key']] ?? 0) - ($datos['copias'][$mesAnterior['key']] ?? 0);
            echo '<td class="' . ($dif > 0 ? 'dif-sube' : 'dif-baja') . '">' . ($dif > 0 ? '+' : '') . number_format($dif, 0, ',', '.') . '</td>';
        }
        echo '</tr>';
    }

    echo '<tr class="total"><td>Total</td><td class="num">' . count($maquinas) . '</td>';
    foreach ($periodosComp as $p) {
        echo '<td class="num">' . number_format($totalCopias[$p['key']] ?? 0, 0, ',', '.') . '</td>';
        echo '<td class="num">' . (($totalCosto[$p['key']] ?? 0) > 0 ? number_format($totalCosto[$p['key']], 0, ',', '.') : '-') . '</td>';
    }
    if ($mesAnterior) {
        $difTotal = ($totalCopias[$mesFin['key']] ?? 0) - ($totalCopias[$mesAnterior['key']] ?? 0);
        echo '<td class="num">' . ($difTotal > 0 ? '+' : '') . number_format($difTotal, 0, ',', '.') . '</td>';
    }
    echo '</tr>';

    /*
       EL IVA Y EL TOTAL, PARA QUE CUADRE CONTRA LA FACTURA

       El costo que dan los contadores es neto. La factura de Dimacofi muestra
       abajo "Total Neto", "IVA 19%" y "Total", y quien recibe esto compara
       contra el ultimo. Estas dos lineas cierran esa cuenta sin tener que
       sacarla con calculadora.

       El IVA se calcula sobre el neto de cada mes y se redondea como lo hace
       el SII: al peso. Si un mes no tiene costos cargados, queda en blanco en
       vez de mostrar un cero que no significa nada.
    */
    $columnasAntesDeLosMeses = 2;
    $ivaPorMes = [];
    foreach ($periodosComp as $p) {
        $netoMes = (int)($totalCosto[$p['key']] ?? 0);
        $ivaPorMes[$p['key']] = $netoMes > 0 ? (int)round($netoMes * 0.19) : 0;
    }

    /* IVA */
    echo '<tr class="total-iva"><td colspan="' . $columnasAntesDeLosMeses . '">IVA 19%</td>';
    foreach ($periodosComp as $p) {
        $iva = $ivaPorMes[$p['key']] ?? 0;
        echo '<td class="num"></td>';
        echo '<td class="num">' . ($iva > 0 ? number_format($iva, 0, ',', '.') : '-') . '</td>';
    }
    if ($mesAnterior) echo '<td></td>';
    echo '</tr>';

    /* Total con IVA: este es el numero que dice la factura. */
    echo '<tr class="total-con-iva"><td colspan="' . $columnasAntesDeLosMeses . '">Total con IVA</td>';
    foreach ($periodosComp as $p) {
        $netoMes = (int)($totalCosto[$p['key']] ?? 0);
        $conIva = $netoMes + ($ivaPorMes[$p['key']] ?? 0);
        echo '<td class="num"></td>';
        echo '<td class="num">' . ($conIva > 0 ? number_format($conIva, 0, ',', '.') : '-') . '</td>';
    }
    if ($mesAnterior) echo '<td></td>';
    echo '</tr>';

    echo '</tbody></table>';

    /* Se dice en palabras contra qué línea de la factura se compara cada cosa:
       quien recibe esto no tiene por qué saberlo de memoria. */
    $netoFin = (int)($totalCosto[$mesFin['key']] ?? 0);
    if ($netoFin > 0) {
        $ivaFin = (int)round($netoFin * 0.19);
        echo '<p class="nota-cuadre">Para cuadrar con la factura de ' . h($mesFin['label']) . ': '
           . '<b>Total Neto ' . number_format($netoFin, 0, ',', '.') . '</b>, '
           . 'IVA 19% ' . number_format($ivaFin, 0, ',', '.') . ', '
           . '<b>Total ' . number_format($netoFin + $ivaFin, 0, ',', '.') . '</b>. '
           . 'El detalle de m&aacute;s abajo est&aacute; en neto, que es el costo de las copias sin impuesto.</p>';
    }

    /* ---------- 2. DETALLE POR IMPRESORA ---------- */
    echo '<div class="sub-titulo">2. Detalle por impresora</div>';
    echo '<table><thead><tr>';
    echo '<th rowspan="2">Sucursal</th><th rowspan="2">Ubicaci&oacute;n</th><th rowspan="2">HH</th>'
       . '<th rowspan="2">Tipo impresora</th><th rowspan="2">IP</th>';
    foreach ($periodosComp as $p) echo '<th colspan="3" class="mes">' . h($p['label']) . '</th>';
    echo '</tr><tr>';
    foreach ($periodosComp as $p) {
        echo '<th class="sub">Copias total</th><th class="sub">Copias mes</th><th class="sub">Costo mes</th>';
    }
    echo '</tr></thead><tbody>';

    foreach ($maquinas as $m) {
        echo '<tr>';
        echo '<td class="branch">' . h($m['sucursal']) . '</td>';
        echo '<td class="loc">' . h($m['ubicacion_fisica']) . '</td>';
        echo '<td>' . h($m['hh']) . '</td>';
        echo '<td>' . h($m['tipo_uso'] ?: 'N/A') . '</td>';
        echo '<td>' . h($m['ip'] ?: 'N/A') . '</td>';
        foreach ($periodosComp as $p) {
            $l = $m['lecturas'][$p['key']] ?? null;
            $tot = ($l && $l['copias_total'] !== null && $l['copias_total'] !== '') ? (int)$l['copias_total'] : null;
            $cop = ($l && $l['copias_mes'] !== null && $l['copias_mes'] !== '') ? (int)$l['copias_mes'] : null;
            $cos = ($l && $l['costo_mes'] !== null && (int)$l['costo_mes'] !== 0) ? (int)$l['costo_mes'] : null;
            echo '<td class="num">' . ($tot !== null ? number_format($tot, 0, ',', '.') : '<span class="sin">-</span>') . '</td>';
            echo '<td class="num">' . ($cop !== null ? number_format($cop, 0, ',', '.') : '<span class="sin">-</span>') . '</td>';
            echo '<td class="num">' . ($cos !== null ? number_format($cos, 0, ',', '.') : '<span class="sin">-</span>') . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table>';
    echo '</body></html>';
    exit;
}

try {
    $sql = "SELECT
                i.sucursal,
                i.ubicacion_fisica,
                i.hh,
                i.ip,
                i.tipo_uso,
                hc.copias_total,
                hc.copias_mes,
                hc.fecha_registro
            FROM impresoras i
            LEFT JOIN historial_contadores hc
                ON i.hh COLLATE utf8mb4_general_ci = hc.hh COLLATE utf8mb4_general_ci
                AND (hc.mes = :mes_str OR hc.mes = :mes_int)
                AND hc.anio = :anio";

    $params = [
        ':mes_str' => $mes_actual_str,
        ':mes_int' => $mes_actual_int,
        ':anio' => $anio_actual
    ];

    if ($hh_filtro !== '') {
        $sql .= " WHERE (
            i.hh COLLATE utf8mb4_general_ci LIKE :hh_1
            OR COALESCE(i.sucursal, '') COLLATE utf8mb4_general_ci LIKE :hh_2
            OR COALESCE(i.ubicacion_fisica, '') COLLATE utf8mb4_general_ci LIKE :hh_3
            OR COALESCE(i.ip, '') COLLATE utf8mb4_general_ci LIKE :hh_4
            OR COALESCE(i.tipo_uso, '') COLLATE utf8mb4_general_ci LIKE :hh_5
        )";
        $busquedaGeneral = '%' . $hh_filtro . '%';
        $params[':hh_1'] = $busquedaGeneral;
        $params[':hh_2'] = $busquedaGeneral;
        $params[':hh_3'] = $busquedaGeneral;
        $params[':hh_4'] = $busquedaGeneral;
        $params[':hh_5'] = $busquedaGeneral;
    }

    $sql .= " ORDER BY i.sucursal ASC, i.hh ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $resultados = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $total_registros = count($resultados);
    $total_con_lectura = 0;
    $total_sin_lectura = 0;

    foreach ($resultados as $fila) {
        if ($fila['copias_total'] !== null && $fila['copias_total'] !== '') $total_con_lectura++;
        else $total_sin_lectura++;
    }
} catch (PDOException $e) {
    die("<div style='padding:20px; background:#dc3545; color:#fff;'>Error SQL: " . h($e->getMessage()) . "</div>");
}

/*
   =========================================================
   VISTA COMPARATIVA: LOS ÚLTIMOS MESES UNO AL LADO DEL OTRO
   Es la misma forma en que estaba el Excel: una fila por impresora y, por cada
   mes, sus tres números (copias total, copias del mes y costo del mes). Sirve para
   comparar de un vistazo si una máquina subió o bajó.

   Se arma con la misma cuenta de periodos que ya usaba el Excel comparativo, así
   que la pantalla y el archivo muestran lo mismo.
   =========================================================
*/
$vista_contadores = (isset($_GET['vista']) && $_GET['vista'] === 'comparar') ? 'comparar' : 'mes';
$meses_a_comparar = isset($_GET['meses']) ? max(2, min(6, intval($_GET['meses']))) : 3;
$periodos_comparar = [];
$filas_comparar = [];

/*
   EL COMPARATIVO TERMINA EN EL ÚLTIMO MES CARGADO, NO EN EL DEL CALENDARIO
   Si se anclara al mes de hoy, todos los meses en que todavía no se subieron las
   lecturas saldrían como tres columnas vacías (en agosto, antes de cargar, el
   comparativo mostraba junio, julio y un agosto en blanco).

   Al mirar cuál es el último mes con lecturas, la tabla se corre sola: el día que
   se suban los contadores de agosto, agosto pasa a ser la última columna sin tener
   que tocar nada.
*/
$ultimo_mes_cargado = ultimoPeriodoCargadoContadores($pdo);

/* El mes en que corta el comparativo: el último cargado; si la base está vacía,
   el que esté elegido arriba. */
$mes_hasta_comparar  = $ultimo_mes_cargado['mes']  ?? $mes_actual_int;
$anio_hasta_comparar = $ultimo_mes_cargado['anio'] ?? $anio_actual;

if ($vista_contadores === 'comparar') {
    try {
        $periodos_comparar = periodosComparacionContadores($mes_hasta_comparar, $anio_hasta_comparar, $meses_a_comparar);

        $joinComp = [];
        $paramsComp = [];
        foreach ($periodos_comparar as $idx => $p) {
            $joinComp[] = "(hc.anio = :canio_$idx AND (hc.mes = :cmes_i_$idx OR hc.mes = :cmes_s_$idx))";
            $paramsComp[":canio_$idx"]  = $p['anio'];
            $paramsComp[":cmes_i_$idx"] = $p['mes_int'];
            $paramsComp[":cmes_s_$idx"] = $p['mes_str'];
        }

        $sqlComp = "
            SELECT i.sucursal, i.ubicacion_fisica, i.hh, i.ip, i.tipo_uso,
                   hc.mes, hc.anio, hc.copias_total, hc.copias_mes, hc.costo_mes
            FROM impresoras i
            LEFT JOIN historial_contadores hc
                ON i.hh COLLATE utf8mb4_general_ci = hc.hh COLLATE utf8mb4_general_ci
                AND (" . implode(' OR ', $joinComp) . ")
        ";

        /* El mismo buscador del listado: si hay algo escrito, filtra igual. */
        if ($hh_filtro !== '') {
            $sqlComp .= " WHERE (
                i.hh COLLATE utf8mb4_general_ci LIKE :cbusca1
                OR COALESCE(i.sucursal, '') COLLATE utf8mb4_general_ci LIKE :cbusca2
                OR COALESCE(i.ubicacion_fisica, '') COLLATE utf8mb4_general_ci LIKE :cbusca3
                OR COALESCE(i.ip, '') COLLATE utf8mb4_general_ci LIKE :cbusca4
                OR COALESCE(i.tipo_uso, '') COLLATE utf8mb4_general_ci LIKE :cbusca5
            )";
            $likeComp = '%' . $hh_filtro . '%';
            for ($k = 1; $k <= 5; $k++) $paramsComp[":cbusca$k"] = $likeComp;
        }

        $sqlComp .= " ORDER BY i.sucursal ASC, i.ubicacion_fisica ASC, i.hh ASC";

        $stmtComp = $pdo->prepare($sqlComp);
        $stmtComp->execute($paramsComp);

        /* Una fila por impresora, con sus lecturas colgadas por periodo. */
        foreach ($stmtComp->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $hh = trim((string)($r['hh'] ?? ''));
            if ($hh === '') continue;
            if (!isset($filas_comparar[$hh])) {
                $filas_comparar[$hh] = [
                    'sucursal' => $r['sucursal'] ?? '',
                    'ubicacion_fisica' => $r['ubicacion_fisica'] ?? '',
                    'hh' => $hh,
                    'ip' => $r['ip'] ?? '',
                    'tipo_uso' => $r['tipo_uso'] ?? '',
                    'lecturas' => [],
                ];
            }
            if (($r['anio'] ?? '') !== '' && ($r['mes'] ?? '') !== '') {
                $clave = intval($r['anio']) . '-' . str_pad((string)intval($r['mes']), 2, '0', STR_PAD_LEFT);
                $filas_comparar[$hh]['lecturas'][$clave] = [
                    'copias_total' => $r['copias_total'],
                    'copias_mes'   => $r['copias_mes'],
                    'costo_mes'    => $r['costo_mes'],
                ];
            }
        }
        $filas_comparar = array_values($filas_comparar);
    } catch (PDOException $e) {
        $filas_comparar = [];
        $periodos_comparar = [];
    }
}

/*
   Los enlaces de las dos vistas. El mes y el año viajan solo para la vista de un
   mes: el comparativo no los usa, porque siempre termina en el último mes cargado.
*/
function urlVistaContadores(string $vista, int $mes, int $anio, string $busqueda, int $mesesComparar): string {
    $q = [];
    if ($vista === 'comparar') {
        $q['vista'] = 'comparar';
        $q['meses'] = $mesesComparar;
    } else {
        $q['mes'] = str_pad((string)$mes, 2, '0', STR_PAD_LEFT);
        $q['anio'] = $anio;
    }
    if ($busqueda !== '') $q['hh'] = $busqueda;
    return 'ver_contadores.php?' . http_build_query($q);
}

$comparacion_tiempo_real = [];
try {
    $sqlComparacion = "
        SELECT
            i.sucursal,
            i.ubicacion_fisica,
            i.hh,
            i.ip,
            i.tipo_uso,
            i.numero_serie,
            i.fecha_compra,
            hc.mes AS ultimo_mes,
            hc.anio AS ultimo_anio,
            hc.copias_total AS ultimo_contador
        FROM impresoras i
        LEFT JOIN historial_contadores hc
            ON hc.id = (
                SELECT h2.id
                FROM historial_contadores h2
                WHERE h2.hh COLLATE utf8mb4_general_ci = i.hh COLLATE utf8mb4_general_ci
                ORDER BY h2.anio DESC, CAST(h2.mes AS UNSIGNED) DESC, h2.id DESC
                LIMIT 1
            )
        WHERE TRIM(COALESCE(i.hh, '')) <> ''
    ";

    $paramsComparacion = [];
    if ($hh_filtro !== '') {
        $sqlComparacion .= " AND (
            i.hh COLLATE utf8mb4_general_ci LIKE :cmp_hh_1
            OR COALESCE(i.sucursal, '') COLLATE utf8mb4_general_ci LIKE :cmp_hh_2
            OR COALESCE(i.ubicacion_fisica, '') COLLATE utf8mb4_general_ci LIKE :cmp_hh_3
            OR COALESCE(i.ip, '') COLLATE utf8mb4_general_ci LIKE :cmp_hh_4
            OR COALESCE(i.tipo_uso, '') COLLATE utf8mb4_general_ci LIKE :cmp_hh_5
        )";
        $busquedaComparacion = '%' . $hh_filtro . '%';
        $paramsComparacion = [
            ':cmp_hh_1' => $busquedaComparacion,
            ':cmp_hh_2' => $busquedaComparacion,
            ':cmp_hh_3' => $busquedaComparacion,
            ':cmp_hh_4' => $busquedaComparacion,
            ':cmp_hh_5' => $busquedaComparacion
        ];
    }

    $sqlComparacion .= " ORDER BY i.sucursal ASC, i.ubicacion_fisica ASC, i.hh ASC";
    $stmtComparacion = $pdo->prepare($sqlComparacion);
    $stmtComparacion->execute($paramsComparacion);
    $comparacion_tiempo_real = $stmtComparacion->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $comparacion_tiempo_real = [];
}

$mes_sugerido = $mes_actual_int + 1;
$anio_sugerido = $anio_actual;
if ($mes_sugerido > 12) {
    $mes_sugerido = 1;
    $anio_sugerido++;
}
$mes_sugerido_str = str_pad((string)$mes_sugerido, 2, '0', STR_PAD_LEFT);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Historial Contadores - Soporte IT</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link rel="stylesheet" href="css/estilos.css">
    <style>
        :root{--black:#111;--yellow:#ffc107;--cyan:#17a2b8;--red:#dc3545;--green:#28a745;--bg:#f4f6f9;--card:#fff;--border:#e5e7eb;--muted:#6b7280;--text:#111827;--blue:#2563eb;--orange:#f59e0b;}
        *{box-sizing:border-box;} body{margin:0;background:var(--bg);color:var(--text);font-family:Arial,Helvetica,sans-serif;overflow:hidden;}
        .main-content{height:100vh;overflow:hidden;display:flex;flex-direction:column;background:var(--bg);}
        .tc-topbar{min-height:78px;background:#fff;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;padding:18px 32px;gap:16px;flex:0 0 auto;box-shadow:0 2px 12px rgba(15,23,42,.04);}
        .tc-title{margin:0;font-size:24px;line-height:1.1;font-weight:900;color:var(--text);}.tc-subtitle{margin-top:5px;font-size:13px;color:var(--muted);font-weight:700;}
        .top-actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap;justify-content:flex-end;}.tc-btn{border:0;border-radius:999px;min-height:42px;padding:0 18px;display:inline-flex;align-items:center;justify-content:center;gap:8px;text-decoration:none;font-size:12px;font-weight:900;text-transform:uppercase;cursor:pointer;white-space:nowrap;}.tc-btn:hover{filter:brightness(.96);transform:translateY(-1px);} .tc-btn-dark{background:#111827;color:#fff;box-shadow:0 8px 18px rgba(17,24,39,.14);} .tc-btn-yellow{background:var(--yellow);color:#111827;} .tc-btn-light{background:#f3f4f6;color:#111827;border:1px solid var(--border);} .tc-btn-green{background:var(--green);color:#fff;}
        .tc-plantilla{display:inline-flex;align-items:center;gap:6px;margin-top:7px;font-size:11.5px;font-weight:800;color:#4b5563;text-decoration:underline}.tc-plantilla:hover{color:#111827}.top-live-export[hidden],#btnDescargarTiempoReal[hidden]{display:none!important}
        .top-live-export{height:42px;min-width:280px;border:1px solid var(--border);border-radius:999px;background:#f9fafb;display:grid;grid-template-columns:1fr;align-content:center;padding:6px 14px;gap:4px;}.top-live-label{display:flex;justify-content:space-between;gap:10px;font-size:10px;font-weight:900;text-transform:uppercase;color:#4b5563;line-height:1;}.top-live-label b{color:#111827}.top-live-bar{height:7px;border-radius:999px;background:#e5e7eb;overflow:hidden;}.top-live-bar span{display:block;width:0;height:100%;background:linear-gradient(90deg,var(--yellow),#ff8c00);transition:width .18s ease;}
        .tc-page{height:calc(100vh - 78px);overflow:auto;padding:24px 32px 46px;max-width:1580px;margin:0 auto;width:100%;}
        .tc-metrics{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;margin-bottom:20px;}.tc-metric{background:var(--card);border:1px solid var(--border);border-radius:14px;padding:16px;display:flex;gap:14px;align-items:center;box-shadow:0 8px 24px rgba(15,23,42,.05);min-height:86px;}.tc-icon{width:50px;height:50px;min-width:50px;border-radius:13px;display:grid;place-items:center;font-size:21px;}.tc-icon-yellow{background:rgba(255,193,7,.16);color:#c58a00;}.tc-icon-blue{background:rgba(37,99,235,.12);color:var(--blue);}.tc-icon-green{background:rgba(22,163,74,.12);color:var(--green);}.tc-icon-orange{background:rgba(245,158,11,.14);color:var(--orange);}.tc-metric small{display:block;color:var(--muted);font-size:11px;font-weight:900;text-transform:uppercase;letter-spacing:.02em;margin-bottom:4px;}.tc-metric b{display:block;font-size:22px;color:var(--text);line-height:1.1;}
        .tc-layout{display:grid;grid-template-columns:330px minmax(0,1fr);gap:20px;align-items:start;}.tc-left{display:grid;gap:16px;}.tc-card{background:var(--card);border:1px solid var(--border);border-radius:14px;box-shadow:0 8px 24px rgba(15,23,42,.05);overflow:hidden;}.tc-card-header{min-height:66px;display:flex;align-items:center;justify-content:space-between;gap:12px;padding:18px 20px;border-bottom:1px solid var(--border);}.tc-card-title{margin:0;font-size:16px;font-weight:900;text-transform:uppercase;color:var(--text);display:flex;align-items:center;gap:10px;}.tc-card-body{padding:20px;}.tc-form{display:grid;gap:14px;}.tc-field label{display:block;font-size:12px;font-weight:900;color:#374151;margin-bottom:7px;text-transform:uppercase;}.tc-control{width:100%;height:44px;border-radius:9px;border:1px solid #d1d5db;background:#fff;padding:0 13px;font-size:14px;color:var(--text);outline:none;font-weight:700;}.tc-control:focus{border-color:var(--yellow);box-shadow:0 0 0 4px rgba(255,193,7,.18);} input[type=file].tc-control{padding:10px;height:auto;min-height:44px;}
        .tc-help{margin-top:14px;border-radius:10px;background:#eff6ff;border:1px solid #bfdbfe;color:#1d4ed8;padding:12px;font-size:12px;line-height:1.45;font-weight:800;display:flex;gap:9px;}.tc-msg{border-radius:12px;padding:13px 14px;font-size:13px;font-weight:900;line-height:1.35;margin-bottom:14px;border-left:5px solid #64748b;background:#f8fafc;color:#334155;}.tc-msg.ok{background:#e8f7ee;color:#147a35;border-left-color:var(--green);}.tc-msg.bad{background:#fdecef;color:#b82130;border-left-color:var(--red);}.tc-msg.warn{background:#fff8df;color:#6b4b00;border-left-color:var(--yellow);}
        .live-export-status{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin:12px 0;}.live-export-status .mini{border:1px solid var(--border);border-radius:10px;background:#fff;padding:10px;}.live-export-status b{display:block;font-size:18px;color:var(--text);}.live-export-status span{display:block;margin-top:2px;font-size:10px;color:var(--muted);font-weight:900;text-transform:uppercase;}.live-progress{height:9px;border-radius:999px;background:#e5e7eb;overflow:hidden;margin:10px 0 12px;}.live-progress span{display:block;height:100%;width:0;background:linear-gradient(90deg,var(--yellow),#ff8c00);transition:width .18s ease;}.live-export-log{max-height:120px;overflow:auto;border:1px solid var(--border);border-radius:10px;background:#f9fafb;padding:9px 10px;font-size:11px;color:#4b5563;font-weight:800;line-height:1.45;}.tc-btn:disabled{opacity:.55;cursor:not-allowed;transform:none!important;filter:none!important;}
        .summary-load{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:8px;margin-bottom:12px;}.summary-load .mini{background:#fff;border:1px solid var(--border);border-radius:10px;padding:9px 10px;}.summary-load b{display:block;font-size:18px;}.summary-load span{display:block;font-size:10px;color:#555;font-weight:900;text-transform:uppercase;margin-top:2px;}
        .tc-table-wrap{overflow:auto;max-width:100%;max-height:calc(100vh - 310px);} .tc-table{width:100%;min-width:820px;border-collapse:collapse;}.tc-table th{position:sticky;top:0;z-index:2;background:#f9fafb;color:var(--muted);font-size:11px;font-weight:900;text-transform:uppercase;text-align:left;padding:13px 18px;border-bottom:1px solid var(--border);white-space:nowrap;}.tc-table td{padding:14px 18px;border-bottom:1px solid var(--border);font-size:14px;color:#374151;vertical-align:middle;background:#fff;}.tc-table tbody tr:hover td{background:#fffdf2;}.tc-branch{color:var(--text);font-weight:900;}.tc-mono{font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;font-size:13px;}.tc-reading{text-align:right;font-weight:900;color:var(--text);font-size:15px;}.tc-badge{display:inline-flex;align-items:center;justify-content:center;min-height:24px;padding:3px 10px;border-radius:999px;font-size:11px;font-weight:900;text-transform:uppercase;white-space:nowrap;}.tc-badge-prod{color:#0369a1;background:#e0f2fe;border:1px solid #bae6fd;}.tc-badge-resp{color:#4b5563;background:#f3f4f6;border:1px solid #d1d5db;}.tc-badge-ok{color:#15803d;background:#dcfce7;border:1px solid #86efac;}.tc-badge-warn{color:#b45309;background:#fef3c7;border:1px solid #fde68a;}.tc-badge-red{color:#b91c1c;background:#fee2e2;border:1px solid #fecaca;}.tc-empty{padding:46px 24px;text-align:center;color:var(--muted);font-weight:700;}.tc-footer-note{padding:15px 20px;background:#f9fafb;border-top:1px solid var(--border);color:var(--muted);font-size:13px;font-weight:700;display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;}
        .load-detail{max-height:230px;overflow:auto;border:1px solid var(--border);border-radius:12px;margin-top:12px;}.load-detail table{width:100%;border-collapse:collapse;font-size:12px;}.load-detail th{background:#111;color:#ffc107;text-align:left;padding:8px;position:sticky;top:0;}.load-detail td{padding:7px 8px;border-bottom:1px solid #eee;}.load-detail .oktxt{color:#147a35;font-weight:900;}.load-detail .errtxt{color:#b82130;font-weight:900;}.load-detail .warntxt{color:#b45309;font-weight:900;}
        /* =========================================================
           LAS DOS VISTAS Y LA GRILLA COMPARATIVA
           Igual que estaba el Excel: una fila por impresora y, por cada mes, copias
           total, copias del mes y costo del mes. Las dos primeras columnas quedan
           pegadas al correr de lado para no perder de vista qué máquina es cada fila.
           ========================================================= */
        .tc-vistas{display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-left:auto;}
        .tc-vista{display:inline-flex;align-items:center;gap:7px;height:30px;padding:0 12px;border:1px solid var(--border);border-radius:8px;background:#fff;color:#4b5563;font-size:11px;font-weight:900;text-transform:uppercase;letter-spacing:.2px;text-decoration:none;white-space:nowrap;}
        .tc-vista i{font-size:10px;}
        .tc-vista:hover{border-color:#ffc107;color:#111;}
        .tc-vista.activa{background:#111;color:#ffc107;border-color:#111;}
        .tc-vista.chico{padding:0 9px;min-width:30px;justify-content:center;}
        /* El informe de qué columna salió cada dato de la factura. */
        .cols-leidas{margin:0 0 14px;padding:12px 14px;border:1px solid var(--border);border-left:4px solid #ffc107;border-radius:8px;background:#fffdf5;}
        .cols-leidas>b{display:block;font-size:12px;font-weight:900;margin-bottom:8px;color:#111;}
        .cols-leidas table{width:100%;border-collapse:collapse;font-size:12px;}
        .cols-leidas th{text-align:left;padding:5px 8px;font-size:10px;font-weight:900;text-transform:uppercase;color:#6b7280;border-bottom:1px solid var(--border);}
        .cols-leidas td{padding:5px 8px;border-bottom:1px solid #f1f5f9;font-weight:700;color:#374151;}
        .cols-leidas td.col-letra{font-family:ui-monospace,Consolas,monospace;font-weight:900;color:#111;width:70px;}
        .cols-nota{display:block;margin-top:8px;font-size:11px;font-weight:700;color:#6b7280;line-height:1.5;}
        .tc-hasta{display:inline-flex;align-items:center;gap:6px;font-size:10.5px;font-weight:900;text-transform:uppercase;color:#6b7280;cursor:help;white-space:nowrap;}
        .tc-hasta i{font-size:10px;color:#9aa3ad;}

        /* Los filtros quedan en la columna de la izquierda, con la tabla al lado.
           Para que los meses quepan igual, la tabla se apretó de columnas más
           abajo (ver .tc-comparar): con eso entran hasta tres meses sin correr
           nada de lado. */

        /* Columnas justas: con 12 columnas cada pixel de relleno se multiplica por
           12, así que bajarlo a 8px es lo que hace que los tres meses quepan al
           lado de los filtros en vez de quedar cortado el último. */
        .tc-comparar{min-width:940px;}
        .tc-comparar th,.tc-comparar td{padding:8px 8px;font-size:13px;}
        /* La fila de arriba con el nombre del mes, y abajo sus tres números. Estos
           valores son el punto de partida; al cargar se recalculan con la altura
           real de cada fila (ver ajustarCabeceraComparar), porque si no calzan
           quedan huecos entre las filas de la cabecera al bajar por la tabla. */
        .tc-comparar thead tr:first-child th{top:0;}
        .tc-comparar thead tr:nth-child(2) th{top:31px;}
        .tc-comparar thead tr:nth-child(3) th{top:61px;}
        /* La tarifa con que se facturó cada mes, debajo de su nombre. */
        .tc-tarifa{background:#1f2937!important;color:#fde68a!important;text-align:center!important;font-size:10px!important;font-weight:900!important;border-left:2px solid #fff;text-transform:none!important;letter-spacing:0!important;}
        .tc-tarifa span{color:#cbd5e1;font-weight:700;}
        .tc-sin-tarifa{color:#9aa3ad!important;font-weight:700;font-style:italic;}
        .tc-mes-grupo{text-align:center!important;background:#111!important;color:#ffc107!important;border-left:2px solid #fff;font-size:11.5px!important;}
        /* La fila de abajo va oscura igual que las de arriba: antes era clara y la
           cabecera quedaba cortada en dos, con un bloque blanco sobre las columnas
           fijas de la izquierda que parecía un hueco. */
        .tc-sub{background:#374151!important;font-size:10px!important;text-align:right!important;color:#e5e7eb!important;}
        .tc-sub-fin{border-right:2px solid #6b7280;}
        .tc-num{text-align:right;font-weight:800;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12.5px;white-space:nowrap;}
        .tc-num-fin{border-right:2px solid #eef1f4;}
        .tc-sin{color:#c4cad1;font-weight:700;}
        /* Las dos columnas que se quedan quietas. */
        .tc-comparar .tc-fija{position:sticky;z-index:4;background:#fff;}
        /* Ojo: el left de la segunda columna tiene que ser igual al ancho de la
           primera, si no se montan al correr la tabla de lado. */
        .tc-comparar .tc-fija-1{left:0;min-width:186px;max-width:186px;border-right:1px solid var(--border);}
        .tc-comparar .tc-fija-2{left:186px;min-width:88px;border-right:2px solid var(--border);}
        .tc-comparar tbody tr:hover .tc-fija{background:#fffdf2;}
        /* Las tres cabeceras de la izquierda, del mismo negro que los meses: así la
           cabecera se lee como un solo bloque y no queda el blanco de antes. Se
           apunta solo a las celdas con rowspan para no pisar el tono de la fila de
           la tarifa ni el de las subcabeceras. */
        .tc-comparar thead tr:first-child th[rowspan]{background:#111!important;color:#fff!important;vertical-align:middle;}
        .tc-comparar thead .tc-fija{z-index:6;}

        /* =========================================================
           EL DISEÑO DEL SISTEMA
           Igual que anexos, impresoras y usuarios: barra negra arriba con borde
           amarillo, los números en fichas chicas, cajas con cabecera negra,
           botones de esquinas rectas y la grilla compacta, de una línea por fila.
           ========================================================= */
        .tc-topbar{min-height:0;background:#111;border-bottom:3px solid var(--yellow);padding:12px 22px;box-shadow:none;}
        .tc-title{color:#fff;font-size:18px;text-transform:uppercase;letter-spacing:.3px;display:flex;align-items:center;gap:10px;}
        .tc-title i{color:var(--yellow);font-size:16px;}
        .tc-subtitle{color:#d1d5db;font-size:12px;margin-top:3px;}
        .tc-btn{border-radius:8px;min-height:36px;padding:0 14px;font-size:11px;letter-spacing:.3px;}
        .tc-btn:hover{transform:none;}
        .top-actions .tc-btn-light{background:#fffdf3;border:1px solid #f0d68a;color:#7a5a00;}
        .top-actions .tc-btn-light:hover{background:var(--yellow);color:#111;}
        .top-actions .tc-btn-dark{background:transparent;border:1px solid #4b5563;color:#fff;box-shadow:none;}
        .top-live-export{height:36px;border-radius:8px;border-color:#374151;background:#1f2937;}
        .top-live-label{color:#d1d5db;}.top-live-label b{color:#fff;}
        .tc-page{height:auto;flex:1 1 auto;min-height:0;padding:14px 22px 22px;max-width:none;}
        .tc-metrics{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:14px;}
        .tc-metric{min-height:0;padding:6px 14px;border-radius:999px;box-shadow:none;gap:0;}
        .tc-metric .tc-icon{display:none;}
        .tc-metric>div{display:flex;align-items:baseline;gap:6px;}
        .tc-metric small{font-size:11px;font-weight:800;color:#4b5563;text-transform:none;letter-spacing:0;}
        .tc-metric b{font-size:13px;font-weight:900;color:#111;}
        .tc-metric:first-child{background:#fff4d6;border-color:#f0d68a;}
        .tc-layout{grid-template-columns:300px minmax(0,1fr);gap:16px;}
        .tc-card{border-radius:10px;box-shadow:none;}
        .tc-card-header{min-height:0;padding:11px 16px;background:#111;border-bottom:2px solid var(--yellow);}
        .tc-card-title{color:#fff;font-size:13.5px;}
        .tc-card-title i{color:var(--yellow);}
        .tc-card-title{white-space:nowrap;}
        .tc-card-header{flex-wrap:wrap;row-gap:8px;}
        .tc-card-header .tc-vistas{flex-wrap:nowrap;}
        .tc-card-header .tc-hasta{color:#9ca3af;}
        .tc-card-body{padding:14px 16px;}
        .tc-card-header .tc-vista{background:#1f2937;border-color:#374151;color:#e5e7eb;}
        .tc-card-header .tc-vista:hover{border-color:var(--yellow);color:#fff;}
        .tc-card-header .tc-vista.activa{background:var(--yellow);border-color:var(--yellow);color:#111;}
        .tc-help{background:#f8fafc;border-color:var(--border);color:#4b5563;font-weight:700;}
        .tc-filtros{display:flex;flex-wrap:wrap;align-items:flex-end;gap:10px;padding:12px 16px;border-bottom:1px solid var(--border);background:#fafbfc;}
        .tc-filtros .tc-field{margin:0;display:flex;flex-direction:column;gap:4px;min-width:130px;}
        .tc-filtros .tc-busca{flex:1 1 260px;}
        .tc-filtros label{font-size:10px;font-weight:900;text-transform:uppercase;color:#555;}
        .tc-filtros .tc-control{height:36px;}
        .tc-table th{background:#111;color:#fff;font-size:10px;padding:8px 10px;border-bottom:2px solid var(--yellow);letter-spacing:.3px;}
        .tc-table td{padding:5px 10px;font-size:12.5px;}
        .tc-table tbody tr:nth-child(even) td{background:#fafbfc;}
        .tc-table tbody tr:hover td{background:#fff8e1;}
        .tc-table-wrap{max-height:calc(100vh - 300px);}
        @media(max-width:1200px){.tc-metrics{grid-template-columns:repeat(2,minmax(0,1fr));}.tc-layout{grid-template-columns:1fr;}.tc-table-wrap{max-height:none;}} @media(max-width:800px){body{overflow:auto}.main-content{height:auto;overflow:visible}.tc-topbar{align-items:flex-start;flex-direction:column;padding:18px}.tc-page{height:auto;overflow:visible;padding:18px}.tc-metrics{grid-template-columns:1fr}.summary-load{grid-template-columns:1fr 1fr}.tc-title{font-size:20px;}}
    </style>
</head>
<body>
<?php include 'sidebar.php'; ?>
<main class="main-content">
    <header class="tc-topbar">
        <div>
            <h1 class="tc-title"><i class="fas fa-print"></i> Contadores de impresoras</h1>
            <div class="tc-subtitle">Las lecturas de Dimacofi mes a mes, por impresora.</div>
        </div>
        <div class="top-actions">

            <?php
                /* El comprobante del mes: resumen por sucursal + detalle por impresora,
                   comparado contra el mes anterior. Termina en el último mes cargado. */
                $etiquetaUlt = '';
                if ($ultimo_mes_cargado) {
                    $mUlt = str_pad((string)$ultimo_mes_cargado['mes'], 2, '0', STR_PAD_LEFT);
                    $etiquetaUlt = ($meses[$mUlt] ?? $mUlt) . ' ' . $ultimo_mes_cargado['anio'];
                }
            ?>
            <a href="ver_contadores.php?comprobante=1&meses=2" class="tc-btn tc-btn-yellow"
               title="Comprobante de <?= h($etiquetaUlt) ?> contra el mes anterior: resumen por sucursal, con el detalle por impresora abajo">
                <i class="fas fa-file-invoice"></i> Comprobante <?= h($etiquetaUlt) ?>
            </a>
            <a href="ver_contadores.php?mes=<?= urlencode($mes_actual_str) ?>&anio=<?= urlencode((string)$anio_actual) ?><?= $hh_filtro !== '' ? '&hh=' . urlencode($hh_filtro) : '' ?>&exportar_6m=1" class="tc-btn tc-btn-green"><i class="fas fa-file-excel"></i> Excel últimos 6 meses</a>
            <?php /* Lee el contador de cada impresora ahora mismo, lo compara con el último
                     de Dimacofi y al terminar baja el Excel. El avance se ve solo mientras lee. */ ?>
            <button type="button" class="tc-btn tc-btn-light" id="btnProcesarTiempoReal" onclick="procesarComparativoTiempoReal()"
                    title="Lee el contador de cada impresora ahora y baja un Excel comparado con el último de Dimacofi">
                <i class="fas fa-rotate"></i> Leer contadores ahora
            </button>
            <div class="top-live-export" hidden title="Avance de la lectura">
                <div class="top-live-label">
                    <span id="liveStatusText">Leyendo</span>
                    <b><span id="liveDone">0</span> / <span id="liveTotalPlain"><?= (int)count($comparacion_tiempo_real) ?></span></b>
                </div>
                <div class="top-live-bar"><span id="liveProgressBar"></span></div>
            </div>
            <button type="button" class="tc-btn tc-btn-green" id="btnDescargarTiempoReal" onclick="descargarExcelComparativoTiempoReal()" hidden><i class="fas fa-download"></i> Bajar de nuevo</button>
            <a href="impresoras.php" class="tc-btn tc-btn-dark"><i class="fas fa-arrow-left"></i> Volver a gestión</a>
        </div>
    </header>

    <section class="tc-page">
        <div class="tc-metrics">
            <article class="tc-metric"><div class="tc-icon tc-icon-yellow"><i class="far fa-calendar-alt"></i></div><div><small>Periodo seleccionado</small><b><?= h($meses[$mes_actual_str]) ?> <?= h($anio_actual) ?></b></div></article>
            <article class="tc-metric"><div class="tc-icon tc-icon-blue"><i class="fas fa-print"></i></div><div><small>Máquinas encontradas</small><b><?= number_format($total_registros, 0, ',', '.') ?></b></div></article>
            <article class="tc-metric"><div class="tc-icon tc-icon-green"><i class="fas fa-check-circle"></i></div><div><small>Con lectura</small><b><?= number_format($total_con_lectura, 0, ',', '.') ?></b></div></article>
            <article class="tc-metric"><div class="tc-icon tc-icon-orange"><i class="fas fa-triangle-exclamation"></i></div><div><small>Sin lectura</small><b><?= number_format(max(0, $total_registros - $total_con_lectura), 0, ',', '.') ?></b></div></article>
        </div>

        <div class="tc-layout">
            <aside class="tc-left">

                <section class="tc-card">
                    <div class="tc-card-header"><h2 class="tc-card-title"><i class="fas fa-upload"></i> Subir contador mensual</h2></div>
                    <div class="tc-card-body">
                        <form method="POST" enctype="multipart/form-data" class="tc-form">
                            <input type="hidden" name="accion" value="subir_contadores">
                            <div class="tc-field"><label for="mes_carga">Mes a cargar</label><select id="mes_carga" name="mes_carga" class="tc-control"><?php foreach ($meses as $num => $nombre): ?><option value="<?= intval($num) ?>" <?= ((string)$num === $mes_sugerido_str) ? 'selected' : '' ?>><?= h($nombre) ?></option><?php endforeach; ?></select></div>
                            <div class="tc-field"><label for="anio_carga">Año</label><select id="anio_carga" name="anio_carga" class="tc-control"><?php foreach ($anios as $a): ?><option value="<?= intval($a) ?>" <?= (intval($a) === intval($anio_sugerido)) ? 'selected' : '' ?>><?= intval($a) ?></option><?php endforeach; ?></select></div>
                            <div class="tc-field"><label for="archivo_contadores">Excel, CSV o PDF</label><input id="archivo_contadores" type="file" name="archivo_contadores" class="tc-control" accept=".csv,.txt,.xlsx,.pdf" required>
                                <a href="?plantilla=1" class="tc-plantilla"><i class="fas fa-download"></i> Bajar plantilla CSV</a></div>
                            <button type="submit" class="tc-btn tc-btn-green" onclick="return confirm('¿Subir contadores para el mes seleccionado? Si ya existen, se actualizarán.');"><i class="fas fa-upload"></i> Subir contadores</button>
                        </form>
                        <div class="tc-help"><i class="fas fa-circle-info"></i><span>Sube el detalle de Dimacofi tal como llega: <b>Excel, CSV o PDF</b>. El sistema saca solo el HH, la lectura actual, las copias y el monto de cada máquina, y con el PDF además revisa que calce con los totales del documento.</span></div>
                    </div>
                </section>

            </aside>

            <section class="tc-card">
                <div class="tc-card-header">
                    <h2 class="tc-card-title">
                        <i class="fas fa-list"></i>
                        <?= $vista_contadores === 'comparar' ? 'Comparativo de contadores' : 'Listado de lecturas' ?>
                    </h2>

                    <?php /* Las dos formas de mirar lo mismo: el mes solo, o los últimos
                             meses uno al lado del otro como estaba en el Excel. */ ?>
                    <div class="tc-vistas">
                        <a class="tc-vista <?= $vista_contadores === 'mes' ? 'activa' : '' ?>"
                           href="<?= h(urlVistaContadores('mes', $mes_actual_int, $anio_actual, $hh_filtro, $meses_a_comparar)) ?>">
                            <i class="fas fa-calendar-day"></i> Solo este mes
                        </a>
                        <a class="tc-vista <?= $vista_contadores === 'comparar' ? 'activa' : '' ?>"
                           href="<?= h(urlVistaContadores('comparar', $mes_actual_int, $anio_actual, $hh_filtro, $meses_a_comparar)) ?>">
                            <i class="fas fa-table-columns"></i> Comparar <?= (int)$meses_a_comparar ?> meses
                        </a>
                        <?php if ($vista_contadores === 'comparar'): ?>
                            <?php /* El 2 sirve para ver justo un mes contra el anterior. */ ?>
                            <?php foreach ([2, 3, 4, 6] as $cuantos): ?>
                                <a class="tc-vista chico <?= $meses_a_comparar === $cuantos ? 'activa' : '' ?>"
                                   href="<?= h(urlVistaContadores('comparar', $mes_actual_int, $anio_actual, $hh_filtro, $cuantos)) ?>"
                                   title="Comparar los últimos <?= $cuantos ?> meses"><?= $cuantos ?></a>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <?php if ($vista_contadores === 'mes'): ?>
                        <span class="tc-badge <?= $total_sin_lectura > 0 ? 'tc-badge-warn' : 'tc-badge-ok' ?>"><?= $total_sin_lectura > 0 ? number_format($total_sin_lectura, 0, ',', '.') . ' sin lectura' : 'Todo OK' ?></span>
                    <?php else: ?>
                        <span class="tc-badge tc-badge-prod"><?= count($filas_comparar) ?> impresora(s)</span>
                        <?php if ($ultimo_mes_cargado): ?>
                            <?php $mesUltStr = str_pad((string)$ultimo_mes_cargado['mes'], 2, '0', STR_PAD_LEFT); ?>
                            <span class="tc-hasta" title="El comparativo termina en el último mes que tiene lecturas cargadas. Cuando subas el mes siguiente, se agrega solo.">
                                <i class="fas fa-circle-info"></i>
                                último cargado: <?= h(($meses[$mesUltStr] ?? $mesUltStr) . ' ' . $ultimo_mes_cargado['anio']) ?>
                            </span>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>

                <?php /* Buscar y elegir el mes, en una fila arriba de la tabla: igual que en
                         anexos, impresoras y usuarios. */ ?>
                <form method="GET" class="tc-filtros">
                    <div class="tc-field tc-busca"><label for="hh">Buscar</label><input id="hh" type="text" name="hh" class="tc-control" placeholder="HH, sucursal o ubicación…" value="<?= h($hh_filtro) ?>"></div>
                    <div class="tc-field"><label for="mes">Mes</label><select id="mes" name="mes" class="tc-control"><?php foreach ($meses as $num => $nombre): ?><option value="<?= h($num) ?>" <?= ((string)$num === $mes_actual_str) ? 'selected' : '' ?>><?= h($nombre) ?></option><?php endforeach; ?></select></div>
                    <div class="tc-field"><label for="anio">Año</label><select id="anio" name="anio" class="tc-control"><?php foreach ($anios as $a): ?><option value="<?= intval($a) ?>" <?= (intval($a) === intval($anio_actual)) ? 'selected' : '' ?>><?= intval($a) ?></option><?php endforeach; ?></select></div>
                    <button type="submit" class="tc-btn tc-btn-dark"><i class="fas fa-search"></i> Buscar</button>
                    <?php if ($hh_filtro !== ''): ?><a href="ver_contadores.php?mes=<?= urlencode($mes_actual_str) ?>&anio=<?= urlencode((string)$anio_actual) ?>" class="tc-btn tc-btn-light"><i class="fas fa-eraser"></i> Limpiar</a><?php endif; ?>
                </form>

                <div class="tc-card-body" style="padding-bottom:0;">
                    <?php if ($mensaje_carga !== ''): ?>
                        <div class="tc-msg <?= h($tipo_mensaje) ?>"><?= h($mensaje_carga) ?></div>

                        <?php /* De qué columna del archivo salió cada dato, para poder
                                 comprobarlo contra la factura sin adivinar. */ ?>
                        <?php if (!empty($columnas_reconocidas)): ?>
                            <div class="cols-leidas">
                                <b>Columnas que leí de tu archivo:</b>
                                <table>
                                    <thead><tr><th>Dato</th><th>Columna</th><th>Título en el archivo</th></tr></thead>
                                    <tbody>
                                    <?php foreach ($columnas_reconocidas as $cl): ?>
                                        <tr>
                                            <td><?= h($cl['dato']) ?></td>
                                            <td class="col-letra"><?= h($cl['columna']) ?></td>
                                            <td><?= h($cl['titulo']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                                <span class="cols-nota">El costo se guarda tal como viene en <b>Valor Pesos BN</b>. No se calcula ni se estima: si esa columna viene vacía o en cero, el costo no se toca.</span>
                            </div>
                        <?php endif; ?>
                        <?php if ($resumen_carga['procesadas'] > 0 || $resumen_carga['errores'] > 0 || $resumen_carga['sin_contador'] > 0): ?>
                            <div class="summary-load">
                                <div class="mini"><b><?= number_format($resumen_carga['procesadas'], 0, ',', '.') ?></b><span>Procesadas</span></div>
                                <div class="mini"><b><?= number_format($resumen_carga['insertadas'], 0, ',', '.') ?></b><span>Nuevas</span></div>
                                <div class="mini"><b><?= number_format($resumen_carga['actualizadas'], 0, ',', '.') ?></b><span>Actualizadas</span></div>
                                <div class="mini"><b><?= number_format($resumen_carga['sin_contador'], 0, ',', '.') ?></b><span>Sin contador</span></div>
                                <div class="mini"><b><?= number_format($resumen_carga['errores'], 0, ',', '.') ?></b><span>Errores</span></div>
                            </div>
                            <?php if ($detalle_carga): ?>
                                <div class="load-detail"><table><thead><tr><th>Estado</th><th>HH</th><th>Contador</th><th>Copias mes</th><th>Mensaje</th></tr></thead><tbody>
                                    <?php foreach (array_slice($detalle_carga, 0, 80) as $d): ?>
                                        <?php $cls = $d['estado'] === 'error' ? 'errtxt' : (($d['msg'] ?? '') !== 'OK' ? 'warntxt' : 'oktxt'); ?>
                                        <tr><td class="<?= h($cls) ?>"><?= h($d['estado']) ?></td><td><?= h($d['hh']) ?></td><td><?= is_numeric($d['contador']) ? number_format((float)$d['contador'], 0, ',', '.') : h($d['contador']) ?></td><td><?= isset($d['copias_mes']) ? number_format((float)$d['copias_mes'], 0, ',', '.') : '-' ?></td><td><?= h($d['msg'] ?? '') ?></td></tr>
                                    <?php endforeach; ?>
                                </tbody></table></div>
                            <?php endif; ?>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>

                <?php if ($vista_contadores === 'comparar'): ?>
                    <?php /*
                       LA GRILLA COMPARATIVA
                       Una fila por impresora y, por cada mes, sus tres números. Las
                       columnas de la izquierda quedan pegadas al desplazarse de lado,
                       que si no, con seis meses se pierde de vista de qué máquina es
                       cada fila.
                    */ ?>
                    <?php if (!$filas_comparar): ?>
                        <div class="tc-empty"><i class="fas fa-circle-info"></i>No hay impresoras que calcen con la búsqueda.</div>
                    <?php else: ?>
                    <div class="tc-table-wrap">
                        <table class="tc-table tc-comparar">
                            <thead>
                                <tr>
                                    <th class="tc-fija tc-fija-1" rowspan="3">Sucursal / ubicación</th>
                                    <th class="tc-fija tc-fija-2" rowspan="3">HH</th>
                                    <th rowspan="3">Tipo</th>
                                    <?php foreach ($periodos_comparar as $p): ?>
                                        <th colspan="3" class="tc-mes-grupo"><?= h($p['label']) ?></th>
                                    <?php endforeach; ?>
                                </tr>
                                <?php /* Debajo del nombre del mes, con qué tarifa se facturó ese
                                         mes: el tipo de cambio, la tarifa UF y el valor de la hoja
                                         que resulta. Cada mes tiene los suyos. */ ?>
                                <tr>
                                    <?php foreach ($periodos_comparar as $p): ?>
                                        <?php $vp = leerValoresPeriodo($pdo, $p['mes_int'], $p['anio']); ?>
                                        <th colspan="3" class="tc-tarifa">
                                            <?php if ($vp && $vp['valor_hoja'] !== null): ?>
                                                Valor hoja $<?= number_format((float)$vp['valor_hoja'], 2, ',', '.') ?>
                                                <span>· UF <?= rtrim(rtrim(number_format((float)$vp['tarifa_uf'], 6, ',', '.'), '0'), ',') ?>
                                                · cambio <?= number_format((float)$vp['tipo_cambio'], 2, ',', '.') ?></span>
                                            <?php else: ?>
                                                <span class="tc-sin-tarifa">sin tarifa cargada</span>
                                            <?php endif; ?>
                                        </th>
                                    <?php endforeach; ?>
                                </tr>
                                <tr>
                                    <?php foreach ($periodos_comparar as $p): ?>
                                        <th class="tc-sub">Copias total</th>
                                        <th class="tc-sub">Copias mes</th>
                                        <th class="tc-sub tc-sub-fin">Costo mes</th>
                                    <?php endforeach; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $nComp = 0; foreach ($filas_comparar as $fila): $nComp++; ?>
                                    <?php $tipoComp = trim((string)($fila['tipo_uso'] ?? '')); ?>
                                    <tr>
                                        <td class="tc-fija tc-fija-1">
                                            <span class="tc-branch"><?= h($fila['sucursal'] ?: 'Sin sucursal') ?></span>
                                            <?php $ubiComp = trim((string)($fila['ubicacion_fisica'] ?? '')); ?>
                                            <?php if ($ubiComp !== ''): ?><div class="tc-location"><?= h($ubiComp) ?></div><?php endif; ?>
                                        </td>
                                        <td class="tc-fija tc-fija-2"><span class="tc-mono"><?= h($fila['hh'] ?: 'N/A') ?></span></td>
                                        <td><span class="tc-badge <?= (strcasecmp($tipoComp, 'Respaldo') === 0) ? 'tc-badge-resp' : 'tc-badge-prod' ?>"><?= h($tipoComp !== '' ? $tipoComp : 'N/A') ?></span></td>
                                        <?php foreach ($periodos_comparar as $p): ?>
                                            <?php
                                                $l = $fila['lecturas'][$p['key']] ?? null;
                                                $tot = ($l && $l['copias_total'] !== null && $l['copias_total'] !== '') ? (float)$l['copias_total'] : null;
                                                $cop = ($l && $l['copias_mes'] !== null && $l['copias_mes'] !== '') ? (float)$l['copias_mes'] : null;
                                                /* El costo en 0 se muestra como "sin dato": la base lo trae
                                                   cargado hasta marzo 2026 y desde abril viene en cero, así
                                                   que un "$0" haría creer que la máquina no costó nada. */
                                                $cos = ($l && $l['costo_mes'] !== null && $l['costo_mes'] !== '' && (float)$l['costo_mes'] != 0)
                                                    ? (float)$l['costo_mes'] : null;
                                            ?>
                                            <td class="tc-num"><?= $tot !== null ? number_format($tot, 0, ',', '.') : '<span class="tc-sin">-</span>' ?></td>
                                            <td class="tc-num"><?= $cop !== null ? number_format($cop, 0, ',', '.') : '<span class="tc-sin">-</span>' ?></td>
                                            <td class="tc-num tc-num-fin"><?= $cos !== null ? '$' . number_format($cos, 0, ',', '.') : '<span class="tc-sin">-</span>' ?></td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="tc-footer-note">
                        <span><?= count($filas_comparar) ?> impresora(s) &middot; <?= count($periodos_comparar) ?> meses</span>
                        <span>De <?= h($periodos_comparar[0]['label'] ?? '') ?> a <?= h($periodos_comparar[count($periodos_comparar)-1]['label'] ?? '') ?></span>
                    </div>
                    <script>
                    /*
                       Las tres filas de la cabecera quedan pegadas al bajar por la
                       tabla. Para eso cada una necesita su "top" y tiene que calzar
                       con la altura real de las de arriba: si no calza, al bajar
                       aparecen huecos entre ellas. Se mide y se aplica acá en vez de
                       dejarlo escrito a mano en el CSS, así sigue calzando aunque
                       cambie el alto de la letra o el relleno de las celdas.
                    */
                    (function ajustarCabeceraComparar() {
                        const tabla = document.querySelector('.tc-comparar');
                        if (!tabla || !tabla.tHead) return;

                        const acomodar = () => {
                            const filas = Array.from(tabla.tHead.rows);
                            let acumulado = 0;
                            filas.forEach((fila) => {
                                Array.from(fila.cells).forEach((celda) => {
                                    celda.style.top = acumulado + 'px';
                                });
                                acumulado += fila.getBoundingClientRect().height;
                            });
                        };

                        acomodar();
                        /* Al cambiar el ancho cambian los saltos de línea de la
                           primera columna, y con eso el alto de las filas. */
                        if (window.ResizeObserver) {
                            new ResizeObserver(acomodar).observe(tabla);
                        } else {
                            window.addEventListener('resize', acomodar);
                        }
                    })();
                    </script>
                    <?php endif; ?>

                <?php elseif ($total_registros > 0): ?>
                    <div class="tc-table-wrap">
                        <table class="tc-table">
                            <thead><tr><th>Sucursal / ubicación</th><th>HH</th><th>IP</th><th>Tipo</th><th style="text-align:right;">Contador</th><th style="text-align:right;">Copias mes</th><th>Estado</th></tr></thead>
                            <tbody>
                                <?php foreach ($resultados as $fila): ?>
                                    <?php $tipo = trim((string)($fila['tipo_uso'] ?? '')); $tieneLectura = ($fila['copias_total'] !== null && $fila['copias_total'] !== ''); ?>
                                    <tr>
                                        <td>
                                            <span class="tc-branch"><?= h($fila['sucursal'] ?: 'Sin sucursal') ?></span>
                                            <?php $ubicacionTabla = trim((string)($fila['ubicacion_fisica'] ?? '')); ?>
                                            <?php if ($ubicacionTabla !== ''): ?>
                                                <div class="tc-location"><?= h($ubicacionTabla) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td><span class="tc-mono"><?= h($fila['hh'] ?: 'N/A') ?></span></td>
                                        <td><span class="tc-mono"><?= h($fila['ip'] ?: 'N/A') ?></span></td>
                                        <td><span class="tc-badge <?= (strcasecmp($tipo, 'Respaldo') === 0) ? 'tc-badge-resp' : 'tc-badge-prod' ?>"><?= h($tipo !== '' ? $tipo : 'N/A') ?></span></td>
                                        <td class="tc-reading"><?= $tieneLectura ? number_format((float)$fila['copias_total'], 0, ',', '.') : '-' ?></td>
                                        <td class="tc-reading"><?= ($fila['copias_mes'] !== null && $fila['copias_mes'] !== '') ? number_format((float)$fila['copias_mes'], 0, ',', '.') : '-' ?></td>
                                        <td><?= $tieneLectura ? '<span class="tc-badge tc-badge-ok">OK</span>' : '<span class="tc-badge tc-badge-warn">Sin lectura</span>' ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="tc-footer-note"><span>Mostrando <?= number_format($total_registros, 0, ',', '.') ?> resultado(s).</span><span>Periodo: <?= h($meses[$mes_actual_str]) ?> <?= h($anio_actual) ?></span></div>
                <?php else: ?>
                    <div class="tc-empty"><i class="fas fa-circle-info"></i>No se encontraron lecturas para el periodo seleccionado.</div>
                <?php endif; ?>
            </section>
        </div>
    </section>
</main>
<script>
const impresorasComparativoTiempoReal = <?= json_encode(array_map(function($r) use ($meses) {
    $mes = str_pad((string)intval($r['ultimo_mes'] ?? 0), 2, '0', STR_PAD_LEFT);
    $anio = intval($r['ultimo_anio'] ?? 0);
    return [
        'sucursal' => trim((string)($r['sucursal'] ?? '')),
        'ubicacion_fisica' => trim((string)($r['ubicacion_fisica'] ?? '')),
        'hh' => trim((string)($r['hh'] ?? '')),
        'ip' => trim((string)($r['ip'] ?? '')),
        'tipo_uso' => trim((string)($r['tipo_uso'] ?? '')),
        'numero_serie' => trim((string)($r['numero_serie'] ?? '')),
        'fecha_compra' => trim((string)($r['fecha_compra'] ?? '')),
        'ultimo_mes' => $mes,
        'ultimo_anio' => $anio ?: '',
        'ultimo_periodo' => ($anio && isset($meses[$mes])) ? ($meses[$mes] . ' ' . $anio) : '',
        'ultimo_contador' => ($r['ultimo_contador'] !== null && $r['ultimo_contador'] !== '') ? (int)$r['ultimo_contador'] : ''
    ];
}, $comparacion_tiempo_real), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

let filasComparativoTiempoReal = [];

function textoExcel(v) {
    return String(v ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function numeroContadorExcel(v) {
    const limpio = String(v ?? '').replace(/\./g, '').replace(/,/g, '').replace(/\s+/g, '').trim();
    if (limpio === '' || /n\/a|offline/i.test(limpio)) return '';
    const n = parseInt(limpio, 10);
    return Number.isFinite(n) ? n : '';
}

function setLiveLog(texto) {
    const log = document.getElementById('liveExportLog');
    if (log) log.textContent = texto;
    const status = document.getElementById('liveStatusText');
    if (status) {
        if (/Proceso terminado/i.test(texto)) status.textContent = 'Completo';
        else if (/No hay/i.test(texto)) status.textContent = 'Sin datos';
        else if (/Procesando/i.test(texto)) status.textContent = 'Procesando';
        else status.textContent = 'Listo';
    }
    const topBox = document.querySelector('.top-live-export');
    if (topBox) topBox.title = texto;
}

function setLiveProgress(done, total) {
    const doneEl = document.getElementById('liveDone');
    const totalEl = document.getElementById('liveTotalPlain');
    const bar = document.getElementById('liveProgressBar');
    if (doneEl) doneEl.textContent = done;
    if (totalEl) totalEl.textContent = total;
    if (bar) bar.style.width = total > 0 ? Math.round((done / total) * 100) + '%' : '0%';
}

async function leerContadorTiempoReal(impresora) {
    if (!impresora.ip || !impresora.hh) {
        return {contador: '', estado: 'Sin IP o HH', sistema: ''};
    }

    const url = 'impresoras.php?action=check_toner&id=0'
        + '&ip=' + encodeURIComponent(impresora.ip)
        + '&hh=' + encodeURIComponent(impresora.hh);

    try {
        const resp = await fetch(url, {cache: 'no-store'});
        const data = await resp.json();
        return {
            contador: numeroContadorExcel(data.contador),
            estado: data.estado || '',
            sistema: data.sistema || ''
        };
    } catch (e) {
        return {contador: '', estado: 'Error lectura', sistema: ''};
    }
}

async function procesarComparativoTiempoReal() {
    const total = impresorasComparativoTiempoReal.length;
    const btnProcesar = document.getElementById('btnProcesarTiempoReal');
    const btnDescargar = document.getElementById('btnDescargarTiempoReal');

    filasComparativoTiempoReal = [];
    setLiveProgress(0, total);
    if (btnDescargar) btnDescargar.disabled = true;

    if (!total) {
        setLiveLog('No hay impresoras para procesar con el filtro actual.');
        return;
    }

    if (btnProcesar) btnProcesar.disabled = true;
    const avance = document.querySelector('.top-live-export');
    if (avance) avance.hidden = false;
    setLiveLog('Procesando contadores en tiempo real...');

    for (let i = 0; i < total; i++) {
        const imp = impresorasComparativoTiempoReal[i];
        setLiveLog('Procesando ' + (i + 1) + ' de ' + total + ': HH ' + (imp.hh || 'N/A'));
        const live = await leerContadorTiempoReal(imp);
        const ultimo = imp.ultimo_contador === '' ? '' : Number(imp.ultimo_contador);
        const actual = live.contador === '' ? '' : Number(live.contador);
        const diferencia = (ultimo !== '' && actual !== '' && actual >= ultimo) ? (actual - ultimo) : '';

        filasComparativoTiempoReal.push({
            ...imp,
            contador_tiempo_real: actual,
            diferencia_mes: diferencia,
            estado_lectura: live.estado,
            sistema: live.sistema,
            revisar: actual === '' || ultimo === '' || diferencia === ''
        });
        setLiveProgress(i + 1, total);
    }

    const ok = filasComparativoTiempoReal.filter(f => !f.revisar).length;
    const revisar = filasComparativoTiempoReal.length - ok;
    setLiveLog('Proceso terminado. OK: ' + ok + ' / Revisar: ' + revisar + '. Ya puedes descargar el Excel.');
    if (btnProcesar) btnProcesar.disabled = false;
    if (btnDescargar) {
        btnDescargar.disabled = filasComparativoTiempoReal.length === 0;
        btnDescargar.hidden = filasComparativoTiempoReal.length === 0;
    }
    /* Terminó: el Excel baja solo. "Bajar de nuevo" queda por si se necesita otra vez. */
    if (filasComparativoTiempoReal.length) descargarExcelComparativoTiempoReal();
}

function descargarExcelComparativoTiempoReal() {
    if (!filasComparativoTiempoReal.length) {
        alert('Primero procesa los contadores en tiempo real.');
        return;
    }

    const fecha = new Date();
    const fechaTexto = fecha.toLocaleDateString('es-CL') + ' ' + fecha.toLocaleTimeString('es-CL');
    const columnas = [
        'HH',
        'Sucursal',
        'Ubicacion',
        'Tipo',
        'IP',
        'N/S',
        'Fecha compra',
        'Ultimo periodo historico',
        'Ultimo contador Dimacofi',
        'Contador tiempo real',
        'Cantidad impresion calculada',
        'Estado lectura',
        'Observacion'
    ];

    let html = `<!doctype html><html><head><meta charset="UTF-8"><style>
        table{border-collapse:collapse;font-family:Arial,Helvetica,sans-serif;font-size:11px;}
        th{background:#111;color:#ffc107;border:1px solid #555;padding:6px;text-transform:uppercase;font-weight:900;}
        td{border:1px solid #cbd5e1;padding:5px;mso-number-format:"\\@";}
        .title{background:#ffc107;color:#111;font-size:16px;font-weight:900;text-align:center;}
        .num{mso-number-format:"0";text-align:right;font-weight:800;}
        .ok td{background:#e8f7ee;}
        .warn td{background:#fff8df;}
    </style></head><body><table>
        <tr><th class="title" colspan="${columnas.length}">Comparativo contadores tiempo real vs ultimo Dimacofi</th></tr>
        <tr><td colspan="${columnas.length}">Exportado: ${textoExcel(fechaTexto)} - Total impresoras: ${filasComparativoTiempoReal.length}</td></tr>
        <tr>${columnas.map(c => `<th>${textoExcel(c)}</th>`).join('')}</tr>`;

    filasComparativoTiempoReal.forEach(f => {
        const obs = f.revisar ? 'Revisar lectura, contador historico o diferencia negativa' : 'OK';
        html += `<tr class="${f.revisar ? 'warn' : 'ok'}">
            <td>${textoExcel(f.hh)}</td>
            <td>${textoExcel(f.sucursal)}</td>
            <td>${textoExcel(f.ubicacion_fisica)}</td>
            <td>${textoExcel(f.tipo_uso)}</td>
            <td>${textoExcel(f.ip)}</td>
            <td>${textoExcel(f.numero_serie)}</td>
            <td>${textoExcel(f.fecha_compra)}</td>
            <td>${textoExcel(f.ultimo_periodo)}</td>
            <td class="num">${f.ultimo_contador === '' ? '' : f.ultimo_contador}</td>
            <td class="num">${f.contador_tiempo_real === '' ? '' : f.contador_tiempo_real}</td>
            <td class="num">${f.diferencia_mes === '' ? '' : f.diferencia_mes}</td>
            <td>${textoExcel(f.estado_lectura)}</td>
            <td>${textoExcel(obs)}</td>
        </tr>`;
    });

    html += '</table></body></html>';
    const blob = new Blob(['\ufeff' + html], {type: 'application/vnd.ms-excel;charset=utf-8;'});
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    const stamp = fecha.getFullYear() + '-' + String(fecha.getMonth() + 1).padStart(2, '0') + '-' + String(fecha.getDate()).padStart(2, '0');
    a.href = url;
    a.download = 'comparativo_dimacofi_tiempo_real_' + stamp + '.xls';
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    URL.revokeObjectURL(url);
}
</script>
</body>
</html>
