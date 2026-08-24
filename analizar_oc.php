<?php
/*
   Lee el documento de la orden de compra y devuelve lo que puede reconocer:
   la fecha (desde los metadatos del PDF) y el número de OC (solo si el PDF
   trae texto). Los escaneos del RICOH no tienen capa de texto, así que en
   esos casos el número se escribe a mano.

   Uso: POST multipart con el campo "archivo".
*/
require 'conexion.php';
require 'auth.php';

header('Content-Type: application/json; charset=utf-8');

function respuestaOc(array $datos) {
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!esAdmin()) {
    http_response_code(403);
    respuestaOc(['ok' => false, 'error' => 'No tienes permisos.']);
}

$archivo = $_FILES['archivo'] ?? null;
if (!is_array($archivo) || ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($archivo['tmp_name'] ?? ''))) {
    respuestaOc(['ok' => false, 'error' => 'No se recibió el archivo.']);
}
if ((int)($archivo['size'] ?? 0) > 25 * 1024 * 1024) {
    respuestaOc(['ok' => false, 'error' => 'El archivo supera los 25 MB.']);
}

$ext = strtolower(pathinfo(basename((string)$archivo['name']), PATHINFO_EXTENSION));
$rutaTmp = (string)$archivo['tmp_name'];

/* ---------- Fecha: desde los metadatos del PDF, o del nombre del archivo ---------- */
function fechaDesdePdfOc(string $ruta): string {
    // El bloque de información suele ir al final del PDF, así que se lee completo.
    $datos = @file_get_contents($ruta);
    if ($datos === false) return '';
    // Formato PDF: D:AAAAMMDDHHMMSS
    if (preg_match('/\/CreationDate\s*\(\s*D:(\d{4})(\d{2})(\d{2})/', $datos, $m)) {
        $mes = (int)$m[2]; $dia = (int)$m[3];
        if ($mes >= 1 && $mes <= 12 && $dia >= 1 && $dia <= 31) {
            return sprintf('%04d-%02d-%02d', (int)$m[1], $mes, $dia);
        }
    }
    return '';
}

function fechaDesdeNombreOc(string $nombre): string {
    // Los escáneres nombran el archivo con la fecha: 20260728080932562.pdf
    if (preg_match('/(20\d{2})(\d{2})(\d{2})/', $nombre, $m)) {
        $mes = (int)$m[2]; $dia = (int)$m[3];
        if ($mes >= 1 && $mes <= 12 && $dia >= 1 && $dia <= 31) {
            return sprintf('%04d-%02d-%02d', (int)$m[1], $mes, $dia);
        }
    }
    return '';
}

/* ---------- Texto del PDF (si lo tiene) ---------- */
function textoDesdePdfOc(string $ruta): string {
    if (!function_exists('exec')) return '';
    $candidatos = ['pdftotext', 'C:\\Program Files\\Git\\mingw64\\bin\\pdftotext.exe', 'C:\\xampp\\pdftotext.exe'];
    foreach ($candidatos as $bin) {
        // Ruta absoluta que no existe: se descarta antes de invocarla.
        if (strpos($bin, ':') !== false && !is_file($bin)) continue;
        $exe = (strpos($bin, ' ') !== false) ? '"' . $bin . '"' : $bin;
        $lineas = [];
        $codigo = 1;
        @exec($exe . ' -layout -enc UTF-8 ' . escapeshellarg($ruta) . ' - 2>&1', $lineas, $codigo);
        // El código de salida es el único indicador que no depende del idioma
        // de Windows: si no es 0, ese pdftotext no existe o no pudo leer el PDF.
        if ($codigo !== 0) continue;
        $texto = implode("\n", $lineas);
        // Un escaneo devuelve solo saltos de línea y de página: eso no es texto.
        return (trim($texto, " \t\n\r\0\x0B\x0C") !== '') ? $texto : '';
    }
    return '';
}

/* ---------- Número de OC dentro del texto ---------- */
function numeroOcDelTexto(string $texto): string {
    $patrones = [
        '/orden\s+de\s+compra\s*(?:N?[°ºo]\.?)?\s*[:\-]?\s*(\d{3,12})/iu',
        '/\bO\.?\s?C\.?\s*(?:N?[°ºo]\.?)?\s*[:\-]?\s*(\d{3,12})/iu',
        '/\bN[°ºo]\.?\s*(?:de\s+)?orden\s*[:\-]?\s*(\d{3,12})/iu',
        '/\bfolio\s*[:\-]?\s*(\d{3,12})/iu',
        '/\bn[°ºo]\.?\s*[:\-]?\s*(\d{5,12})\b/iu',
    ];
    foreach ($patrones as $p) {
        if (preg_match($p, $texto, $m)) return trim($m[1]);
    }
    return '';
}

/* ---------- Ejecutar ---------- */
$fecha = '';
$numero = '';
$tieneTexto = false;
$aviso = '';

if ($ext === 'pdf') {
    $fecha = fechaDesdePdfOc($rutaTmp);
    $texto = textoDesdePdfOc($rutaTmp);
    $tieneTexto = (trim($texto) !== '');
    if ($tieneTexto) {
        $numero = numeroOcDelTexto($texto);
        if ($numero === '') $aviso = 'El PDF tiene texto pero no reconocí el número de la OC: escríbelo a mano.';
    } else {
        $aviso = 'El documento es un escaneo (imagen), así que el número de la OC hay que escribirlo a mano.';
    }
}

if ($fecha === '') $fecha = fechaDesdeNombreOc(basename((string)$archivo['name']));

respuestaOc([
    'ok'          => true,
    'datos'       => ['numero_oc' => $numero, 'fecha' => $fecha],
    'tiene_texto' => $tieneTexto,
    'aviso'       => $aviso,
]);
