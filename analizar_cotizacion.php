<?php
/*
   Lee una cotización en PDF y devuelve en JSON los datos que logra reconocer
   (proveedor, RUT, folio, fecha y monto total) para pre-llenar el formulario
   de Control de compras. NO guarda nada: es solo una sugerencia que el
   usuario revisa y corrige antes de grabar.

   Uso: POST multipart con el campo "archivo".
*/
require 'conexion.php';
require 'auth.php';

header('Content-Type: application/json; charset=utf-8');

function respuestaCotizacion(array $datos) {
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!esAdmin()) {
    http_response_code(403);
    respuestaCotizacion(['ok' => false, 'error' => 'No tienes permisos.']);
}

$archivo = $_FILES['archivo'] ?? null;
if (!is_array($archivo) || ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($archivo['tmp_name'] ?? ''))) {
    respuestaCotizacion(['ok' => false, 'error' => 'No se recibió el archivo.']);
}

$ext = strtolower(pathinfo(basename((string)$archivo['name']), PATHINFO_EXTENSION));
if ($ext !== 'pdf') {
    // De una imagen no se puede sacar texto sin OCR.
    respuestaCotizacion(['ok' => false, 'error' => 'Solo se puede leer automáticamente un PDF.']);
}
if ((int)($archivo['size'] ?? 0) > 25 * 1024 * 1024) {
    respuestaCotizacion(['ok' => false, 'error' => 'El archivo supera los 25 MB.']);
}

/* ---------- Extraer el texto del PDF ----------
   Se usan dos modos: "-layout" para los datos sueltos (proveedor, fecha, RUT)
   y "-table" para la tabla de artículos, que respeta mucho mejor las columnas. */
function textoDesdePdfCotizacion(string $rutaPdf, string $modo = '-layout'): string {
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
        @exec($exe . ' ' . $modo . ' -enc UTF-8 ' . escapeshellarg($rutaPdf) . ' - 2>&1', $lineas, $codigo);
        // El código de salida es el único indicador que no depende del idioma de
        // Windows: si no es 0, ese pdftotext no existe o no pudo leer el PDF.
        if ($codigo !== 0) continue;
        $texto = implode("\n", $lineas);
        // Un escaneo devuelve solo saltos de línea y de página: eso no es texto.
        return (trim($texto, " \t\n\r\0\x0B\x0C") !== '') ? $texto : '';
    }
    return '';
}

/* ---------- Utilidades de parseo ---------- */

/* Convierte "986.034" o "1.045.891" a número. */
function numeroClp(string $txt): ?float {
    $limpio = str_replace('.', '', trim($txt));
    $limpio = str_replace(',', '.', $limpio);
    return is_numeric($limpio) ? (float)$limpio : null;
}

/* Todos los montos del texto, ya sin los RUT (que tienen el mismo formato). */
function montosDelTexto(string $texto): array {
    // Fuera los RUT: 78.577.530-9 se ve igual que un monto.
    $sinRut = preg_replace('/\b\d{1,3}(?:\.\d{3})+\s*-\s*[\dkK]\b/u', ' ', $texto);
    // Fuera números de cuenta tipo 166-02451-01.
    $sinRut = preg_replace('/\b\d+(?:-\d+)+\b/u', ' ', (string)$sinRut);

    $montos = [];
    if (preg_match_all('/\b\d{1,3}(?:\.\d{3})+\b/u', (string)$sinRut, $m)) {
        foreach ($m[0] as $bruto) {
            $v = numeroClp($bruto);
            if ($v !== null && $v >= 1000) $montos[] = $v;
        }
    }
    return $montos;
}

/* El total: si encuentra neto + IVA(19%) que sumen un tercer monto, ese es.
   Si no, el monto más alto del documento. */
function totalDelTexto(string $texto): ?float {
    $montos = montosDelTexto($texto);
    if (!$montos) return null;

    $unicos = array_values(array_unique($montos));
    foreach ($unicos as $neto) {
        foreach ($unicos as $iva) {
            if ($iva >= $neto) continue;
            if (abs($iva - round($neto * 0.19)) > 2) continue;   // IVA chileno 19%
            $suma = $neto + $iva;
            foreach ($unicos as $posibleTotal) {
                if (abs($posibleTotal - $suma) <= 2) return $posibleTotal;
            }
        }
    }
    return max($montos);
}

function proveedorDelTexto(string $texto): string {
    // 1) Etiqueta explícita: "Razón social : Full Computer Comercial Ltda."
    $etiquetas = ['raz[oó]n social', 'razon_social', 'proveedor', 'empresa'];
    foreach ($etiquetas as $et) {
        if (preg_match('/' . $et . '\s*:?\s*([^\r\n]{3,90})/iu', $texto, $m)) {
            $valor = trim(preg_replace('/\s{2,}/u', ' ', $m[1]));
            $valor = trim($valor, " :\t.-");
            if ($valor !== '') return $valor;
        }
    }
    // 2) Alguna línea con forma societaria.
    foreach (preg_split('/\r\n|\r|\n/u', $texto) as $linea) {
        $l = trim(preg_replace('/\s{2,}/u', ' ', $linea));
        if ($l === '' || mb_strlen($l) > 90) continue;
        if (preg_match('/\b(Ltda|Limitada|S\.?A\.?|SpA|E\.?I\.?R\.?L)\b/iu', $l)) {
            return trim($l, " :\t.-");
        }
    }
    return '';
}

/* Qué se está comprando: toma las líneas de producto que hay entre el
   encabezado "DETALLE" y la fila de totales, y arma una descripción corta. */
/* Deja una línea comparable: sin tildes, sin puntos, en minúsculas.
   Así "I.V.A. 19% $" y "Total. Neto $" se reconocen igual que "IVA" y "TOTAL NETO",
   que cada proveedor escribe distinto. */
function normalizarLineaCotizacion(string $linea): string {
    $t = mb_strtolower(trim($linea), 'UTF-8');
    $t = strtr($t, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n','ü'=>'u']);
    $t = str_replace(['.', ':', '°', 'º'], ' ', $t);
    return trim((string)preg_replace('/\s{2,}/u', ' ', $t));
}

/* Frases con las que termina la tabla de productos y empieza el pie
   (totales, condiciones comerciales, despedida). */
function esFinDeDetalleCotizacion(string $lineaNormalizada): bool {
    if ($lineaNormalizada === '') return false;

    /* Solo corta si la línea EMPIEZA con la frase de cierre. Hay proveedores
       cuya columna de totales queda pegada al final de la línea del producto;
       en ese caso no hay que cortar, sino recortar la parte de los totales. */
    $cortes = [
        'total neto', 'sub total', 'subtotal', 'monto neto', 'neto',
        'i v a', 'iva', 'impuesto', 'total', 'descuento', 'otros',
        'forma de pago', 'condiciones', 'terminos', 'plazo de entrega', 'validez', 'garantia',
        'razon social', 'esperando', 'atentamente', 'despacho', 'observacion',
        'son ', 'nota ',
    ];
    // Algunos proveedores anteponen un número o una marca: "[42]  Subtotal".
    $sinPrefijo = (string)preg_replace('/^[^\p{L}]+/u', '', $lineaNormalizada);
    foreach ($cortes as $c) {
        if (strpos($lineaNormalizada, $c) === 0 || strpos($sinPrefijo, $c) === 0) return true;
    }

    // Pie de página del documento (dirección, teléfono, correo, web).
    if (preg_match('/\b(fono|telefono|e-?mail|www|@)/u', $lineaNormalizada)) return true;

    return false;
}

/* Encabezados con los que los proveedores titulan la columna de productos. */
function esEncabezadoDetalleCotizacion(string $linea): bool {
    return (bool)preg_match('/\b(DETALLE|DESCRIPCI[OÓ]N|GLOSA|PRODUCTO|ART[IÍ]CULO|ITEM|SERVICIO)\b/iu', $linea);
}

/* Códigos de parte (VPN:, SKU:, PN:). Se descartan solo cuando la etiqueta va
   al principio de la línea, para no perder descripciones que la mencionan al final. */
function esCodigoParteCotizacion(string $linea): bool {
    return (bool)preg_match('/^\s*[\p{Lu}\s]{0,12}(SKU|PN|P\/N|VPN|MPN|C[OÓ]DIGO)\s*[:\.]/iu', $linea);
}

/* Separa la descripción de la zona numérica final (precios, cantidad, impuestos).
   Devuelve [descripcion, cola]. La cola puede venir en distinto orden según el
   proveedor: "1 963.900 963.900", "4 UND. 745.000 2.980.000" o "$ 77.000 3 X $ 231.000". */
function partirLineaCotizacion(string $linea): array {
    $unidades = 'UND|UNI|UNID|UNIDAD(?:ES)?|PZA|PZAS|PIEZAS?|C\/U|SET|KIT|CAJA|HRS?|HORAS?|MTS?|METROS?|KG|LT|GL';
    $partes = preg_split('/(\s{2,})/u', $linea, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!is_array($partes)) return [rtrim($linea), ''];

    // Se prueba cortar en cada separador, de izquierda a derecha, y se toma el
    // primero cuyo resto sea puramente numérico (montos, cantidad, %, $, X).
    $acumulado = '';
    for ($i = 0; $i < count($partes); $i++) {
        if ($i % 2 === 1) { $acumulado .= $partes[$i]; continue; }   // separador
        if ($i > 0) {
            $resto = implode('', array_slice($partes, $i));
            $limpio = preg_replace('/\b(?:' . $unidades . ')\.?\b/iu', ' ', $resto);
            $limpio = str_replace(['$', '%'], ' ', (string)$limpio);
            $limpio = preg_replace('/\b[A-Z]\b/u', ' ', (string)$limpio);   // marcas tipo "X" de impuesto
            $soloNumeros = (trim((string)preg_replace('/[\d\.,\s\-]/u', '', (string)$limpio)) === '');
            $tieneMonto  = (bool)preg_match('/\d{1,3}(?:\.\d{3})+/u', $resto);
            if ($soloNumeros && $tieneMonto) {
                return [rtrim($acumulado), trim($resto)];
            }
        }
        $acumulado .= $partes[$i];
    }
    return [rtrim($linea), ''];
}

/* Montos de una línea, descartando los RUT (tienen el mismo formato). */
function montosDeLineaCotizacion(string $linea): array {
    $sinRut = preg_replace('/\b\d{1,3}(?:\.\d{3})+\s*-\s*[\dkK]\b/u', ' ', $linea);
    $montos = [];
    if (preg_match_all('/\b\d{1,3}(?:\.\d{3})+\b/u', (string)$sinRut, $m)) {
        foreach ($m[0] as $bruto) {
            $v = numeroClp($bruto);
            if ($v !== null && $v >= 1000) $montos[] = $v;
        }
    }
    return $montos;
}

/* La cantidad es el entero suelto de la cola, una vez quitados los montos. */
function cantidadDeColaCotizacion(string $cola): ?int {
    $sinMontos = preg_replace('/\b\d{1,3}(?:\.\d{3})+\b/u', ' ', $cola);
    if (preg_match('/\b(\d{1,4})\b/u', (string)$sinMontos, $m)) {
        $c = (int)$m[1];
        if ($c >= 1 && $c <= 9999) return $c;
    }
    return null;
}

/* ¿La línea quedó cortada y sigue en la siguiente? */
function siguePorCortarCotizacion(string $texto): bool {
    return (bool)preg_match('/[-–,\/\(]$/u', trim($texto));
}

/* Artículos de la cotización.
   Idea central: en la tabla, cada producto tiene EXACTAMENTE UNA línea con precio
   (su "ancla"). Las demás líneas son continuación de la descripción. Con eso se
   arma un grupo por ancla, y así los precios nunca se cruzan de producto. */
function itemsDelTexto(string $texto): array {
    $lineas = preg_split('/\r\n|\r|\n/u', $texto);
    if (!is_array($lineas)) return [];

    $ini = -1;
    foreach ($lineas as $i => $l) {
        if (esEncabezadoDetalleCotizacion((string)$l)) { $ini = $i + 1; break; }
    }
    if ($ini === -1) return [];

    // Cada fila: descripción y, si la trae, el precio de esa línea.
    $filas = [];
    for ($i = $ini; $i < count($lineas); $i++) {
        $cruda = (string)$lineas[$i];
        if (trim($cruda) === '') continue;

        list($izquierda, $cola) = partirLineaCotizacion($cruda);
        if ($izquierda !== '' && esFinDeDetalleCotizacion(normalizarLineaCotizacion($izquierda))) break;
        if ($izquierda !== '' && esCodigoParteCotizacion($izquierda)) continue;
        if ($izquierda !== '' && preg_match('/^(cant|un\.?\s*med|precio|codigo|c[oó]digo|item|impuesto)\b/iu', trim($izquierda))) continue;

        $montos = montosDeLineaCotizacion($cola);
        $precio = $montos ? (float)end($montos) : null;   // el último de la fila es el total de la línea
        $descripcion = trim((string)preg_replace('/\s{2,}/u', ' ', $izquierda));
        if ($descripcion === '' && $precio === null) continue;

        $filas[] = [
            'texto'    => $descripcion,
            'precio'   => $precio,
            'cantidad' => cantidadDeColaCotizacion($cola),
        ];
    }
    if (!$filas) return [];

    $anclas = [];
    foreach ($filas as $k => $f) { if ($f['precio'] !== null) $anclas[] = $k; }

    // Sin precios detectables: solo se arman las descripciones.
    if (!$anclas) {
        $grupos = [];
        $actual = '';
        foreach ($filas as $f) {
            if ($f['texto'] === '') continue;
            if ($actual !== '' && (siguePorCortarCotizacion($actual) || preg_match('/^[\p{Ll}\(]/u', $f['texto']))) {
                $actual = rtrim($actual, '-– ') . ' ' . $f['texto'];
            } else {
                if ($actual !== '') $grupos[] = $actual;
                $actual = $f['texto'];
            }
        }
        if ($actual !== '') $grupos[] = $actual;
        $salida = [];
        foreach ($grupos as $g) {
            $salida[] = ['cantidad' => 1, 'descripcion' => $g, 'precio' => ''];
            if (count($salida) >= 25) break;
        }
        return $salida;
    }

    /* Dónde termina un producto y empieza el siguiente:
       - Si la línea del ancla quedó completa, el producto siguiente arranca justo después.
       - Si quedó cortada, se busca la primera línea que claramente empieza otro producto. */
    $cortes = [0];
    for ($a = 0; $a < count($anclas) - 1; $a++) {
        $desde = $anclas[$a];
        $hasta = $anclas[$a + 1];
        $medio = [];
        for ($k = $desde + 1; $k < $hasta; $k++) { if ($filas[$k]['texto'] !== '') $medio[] = $k; }
        if (!$medio) { $cortes[] = $hasta; continue; }

        $textoAncla = $filas[$desde]['texto'];
        if ($textoAncla !== '' && !siguePorCortarCotizacion($textoAncla)) {
            $cortes[] = $medio[0];
            continue;
        }
        $corte = $hasta;
        foreach ($medio as $z => $idx) {
            $previo = ($z === 0) ? $textoAncla : $filas[$medio[$z - 1]]['texto'];
            if (!siguePorCortarCotizacion($previo) && preg_match('/^[\p{Lu}\d]/u', $filas[$idx]['texto'])) {
                $corte = $idx;
                break;
            }
        }
        $cortes[] = $corte;
    }
    $cortes[] = count($filas);

    $items = [];
    for ($g = 0; $g < count($cortes) - 1; $g++) {
        $partesDesc = [];
        $precio = null;
        $cantidad = null;
        for ($k = $cortes[$g]; $k < $cortes[$g + 1]; $k++) {
            if ($filas[$k]['texto'] !== '') $partesDesc[] = $filas[$k]['texto'];
            if ($filas[$k]['precio'] !== null && $precio === null) {
                $precio = $filas[$k]['precio'];
                $cantidad = $filas[$k]['cantidad'];
            }
        }
        $descripcion = trim((string)preg_replace('/\s{2,}/u', ' ', implode(' ', $partesDesc)));
        $descripcion = trim((string)preg_replace('/^[-–]\s*/u', '', $descripcion));
        if ($descripcion === '') continue;
        if (mb_strlen($descripcion, 'UTF-8') > 200) $descripcion = mb_substr($descripcion, 0, 197, 'UTF-8') . '...';
        $items[] = [
            'cantidad'    => $cantidad ?: 1,
            'descripcion' => $descripcion,
            'precio'      => $precio !== null ? (string)(int)round($precio) : '',
        ];
        if (count($items) >= 25) break;
    }
    return $items;
}

function rutDelTexto(string $texto): string {
    if (preg_match('/\b(\d{1,3}(?:\.\d{3})+\s*-\s*[\dkK])\b/u', $texto, $m)) {
        return strtoupper(preg_replace('/\s+/', '', $m[1]));
    }
    return '';
}

function folioDelTexto(string $texto): string {
    $patrones = [
        '/COT[\.\s:]*N?[°º]?[\.\s:]*([\d\.\-]{3,15})/iu',
        '/cotizaci[oó]n\s*(?:N?[°º])?\s*[:\.]?\s*([\d\.\-]{3,15})/iu',
        '/folio\s*[:\.]?\s*([\d\.\-]{3,15})/iu',
        /* Hay proveedores que al número lo titulan "Ref." (MTB: "Ref. : 27072026-20").
           Va al final para no cambiarle la respuesta a ningún PDF que ya se leía
           bien con los de arriba, y exige que empiece con un dígito para no
           confundirse con un "Ref: nuestro pedido". */
        '/\bref(?:erencia)?[\.\s:]*N?[°º]?[\.\s:]*(\d[\d\.\-\/]{3,18})/iu',
    ];
    foreach ($patrones as $p) {
        if (preg_match($p, $texto, $m)) {
            $folio = trim($m[1], " .-");
            if ($folio !== '') return $folio;
        }
    }
    return '';
}

function fechaDelTexto(string $texto): string {
    $meses = [
        'enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6,
        'julio' => 7, 'agosto' => 8, 'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10,
        'noviembre' => 11, 'diciembre' => 12,
    ];
    // "20 de Mayo del 2026"
    if (preg_match('/(\d{1,2})\s+de\s+([a-záéíóúA-ZÁÉÍÓÚ]+)\s+de[l]?\s+(\d{4})/u', $texto, $m)) {
        $mes = mb_strtolower($m[2], 'UTF-8');
        $mes = strtr($mes, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u']);
        if (isset($meses[$mes])) {
            return sprintf('%04d-%02d-%02d', (int)$m[3], $meses[$mes], (int)$m[1]);
        }
    }
    // 20-05-2026 o 20/05/2026
    if (preg_match('/\b(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})\b/u', $texto, $m)) {
        $d = (int)$m[1]; $mm = (int)$m[2]; $y = (int)$m[3];
        if ($d >= 1 && $d <= 31 && $mm >= 1 && $mm <= 12) {
            return sprintf('%04d-%02d-%02d', $y, $mm, $d);
        }
    }
    // 2026-05-20
    if (preg_match('/\b(\d{4})-(\d{2})-(\d{2})\b/u', $texto, $m)) {
        return $m[0];
    }
    return '';
}

/* ---------- Ejecutar ---------- */
$tmpTrabajo = tempnam(sys_get_temp_dir(), 'cot_') . '.pdf';
if (!@copy((string)$archivo['tmp_name'], $tmpTrabajo)) {
    respuestaCotizacion(['ok' => false, 'error' => 'No se pudo procesar el archivo.']);
}

$texto = textoDesdePdfCotizacion($tmpTrabajo);
$textoTabla = textoDesdePdfCotizacion($tmpTrabajo, '-table');
@unlink($tmpTrabajo);

if (trim($texto, " \t\n\r\0\x0B\x0C") === '') {
    respuestaCotizacion([
        'ok' => false,
        'error' => 'No se pudo leer el texto del PDF (puede ser un PDF escaneado). Completa los campos a mano.'
    ]);
}

$total = totalDelTexto($texto);

// La tabla de artículos se lee en modo tabla, que respeta las columnas.
$itemsDetectados = itemsDelTexto($textoTabla !== '' ? $textoTabla : $texto);

/* Señal de confianza: si la suma de los artículos calza con el neto de la
   cotización, la lectura es fiable. Si no, se avisa para que se revise. */
$sumaItems = 0.0;
foreach ($itemsDetectados as $it) { $sumaItems += (float)($it['precio'] !== '' ? $it['precio'] : 0); }
$netoDoc = null;
$montosDoc = array_values(array_unique(montosDelTexto($texto)));
foreach ($montosDoc as $n) {
    foreach ($montosDoc as $i2) {
        if ($i2 >= $n || abs($i2 - round($n * 0.19)) > 2) continue;
        foreach ($montosDoc as $t) { if (abs($t - ($n + $i2)) <= 2) { $netoDoc = $n; break 3; } }
    }
}
$cuadra = ($netoDoc !== null && $sumaItems > 0 && abs($sumaItems - $netoDoc) <= 2);

/* Si los precios no cuadran con el total de la cotización, no se cargan:
   es preferible dejarlos vacíos a poner un precio equivocado. */
$avisoPrecios = '';
if ($itemsDetectados && !$cuadra) {
    foreach ($itemsDetectados as $k => $it) { $itemsDetectados[$k]['precio'] = ''; }
    $avisoPrecios = 'Los precios no calzaron con el total de la cotización, así que quedaron en blanco: complétalos a mano.';
}
$datos = [
    'items'     => $itemsDetectados,
    'proveedor' => proveedorDelTexto($texto),
    'rut'       => rutDelTexto($texto),
    'folio'     => folioDelTexto($texto),
    'fecha'     => fechaDelTexto($texto),
    'monto'     => $total !== null ? (string)(int)round($total) : '',
];

$encontrados = [];
foreach ($datos as $clave => $valor) {
    if ($clave === 'items') {
        if (!empty($valor)) $encontrados[] = count($valor) . ' producto' . (count($valor) === 1 ? '' : 's');
        continue;
    }
    if (trim((string)$valor) !== '') $encontrados[] = $clave;
}

respuestaCotizacion([
    'ok'          => true,
    'datos'       => $datos,
    'encontrados' => $encontrados,
    'aviso'       => $avisoPrecios,
]);
