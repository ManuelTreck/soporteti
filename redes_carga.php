<?php
/*
   CARGAR EQUIPOS DE RED DESDE EL EXCEL
   Se sube el archivo guardado como CSV, el sistema lo compara con lo que ya está
   cargado y muestra tres listas antes de tocar la base:

     - Los que faltan  : se van a agregar.
     - Los que ya están: no se toca nada, se dice con cuál calzó.
     - Los que tienen problema: les falta un dato y no se pueden cargar.

   Nada se guarda hasta que se aprieta el botón de confirmar. Y al confirmar se
   vuelve a revisar uno por uno, por si alguien cargó lo mismo mientras tanto.

   El que manda para saber si un equipo ya está es el NÚMERO DE SERIE junto con el
   MODELO. La serie sola no alcanza: en la planilla hay un mismo aparato anotado
   dos veces con la misma serie y distinto modelo (MonitorControl figura como
   Unifi WLC y como Observium, que son dos servicios en la misma máquina). Si la
   fila no trae serie, se compara por nombre.
*/
require 'conexion.php';
require 'auth.php';
requiereAdmin();

/* Las mismas columnas que usa el listado. Se asegura acá también: se puede entrar
   derecho a esta pantalla sin haber abierto nunca el listado. */
require 'redes_lib.php';

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

try {
    asegurarTablaRedes($pdo);
} catch (Throwable $e) {
    die('Error preparando el inventario de red: ' . h($e->getMessage()));
}

/*
   Los Excel guardados en Windows salen en Windows-1252 y con BOM, así que las
   tildes y las eñes llegan rotas si no se convierten.
*/
function normalizarTextoCsv(string $txt): string {
    $txt = preg_replace('/^\xEF\xBB\xBF/', '', $txt);
    if (!mb_check_encoding($txt, 'UTF-8')) {
        $txt = mb_convert_encoding($txt, 'UTF-8', 'Windows-1252');
    }
    return $txt;
}

/* Excel guarda con punto y coma en español y con coma en inglés. Se elige el
   separador que parta la primera línea en más pedazos. */
function separadorCsv(string $primeraLinea): string {
    $candidatos = [';', ',', "\t", '|'];
    $mejor = ';';
    $maximo = 0;
    foreach ($candidatos as $sep) {
        $n = count(str_getcsv($primeraLinea, $sep));
        if ($n > $maximo) { $maximo = $n; $mejor = $sep; }
    }
    return $mejor;
}

/* Para comparar rótulos de columna sin pelear con tildes, espacios ni mayúsculas. */
function claveRotulo(string $txt): string {
    $txt = mb_strtolower(trim($txt), 'UTF-8');
    $txt = strtr($txt, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n','ü'=>'u','°'=>'','º'=>'']);
    return preg_replace('/[^a-z0-9]+/', '', $txt);
}

/*
   Cómo se llama cada columna en el Excel. Se aceptan varios nombres porque el
   archivo no siempre viene escrito igual.
*/
const COLUMNAS_RED = [
    'nombre'         => ['nombre', 'nombreequipo', 'equipo', 'hostname', 'firewall'],
    'ip_gestion'     => ['ip', 'ipgestion', 'ipdegestion', 'direccionip', 'lan'],
    'marca'          => ['marca', 'fabricante'],
    'modelo'         => ['modelo', 'model'],
    'numero_serie'   => ['serie', 'numeroserie', 'ndeserie', 'nserie', 'serial', 'serialnumber', 'sn'],
    'firmware'       => ['firmware', 'version', 'versionfirmware', 'so', 'fw'],
    'usuario_acceso' => ['usuario', 'user', 'usuarioacceso', 'usuarioadmin'],
    'clave_acceso'   => ['clave', 'password', 'contrasena', 'pass', 'claveacceso'],
    'url_acceso'     => ['url', 'urlacceso', 'acceso', 'direccionweb', 'link', 'ddns'],
    'sucursal'       => ['sucursal', 'ubicacion', 'localidad', 'oficina', 'sitio'],
    'tipo_equipo'    => ['tipo', 'tipoequipo'],
    /* En la planilla, Observaciones trae dos cosas mezcladas: en los firewall es
       la dirección web y en el resto es una nota ("Rack Principal", "SW-BORDADO 3").
       Se separan solas más abajo. */
    'observaciones'  => ['observaciones', 'observacion', 'notas', 'nota', 'comentarios', 'comentario', 'detalle'],
];

/* Encuentra en qué posición viene cada columna. */
function mapearColumnasRed(array $cabecera): array {
    $mapa = [];
    foreach ($cabecera as $pos => $rotulo) {
        $clave = claveRotulo((string)$rotulo);
        if ($clave === '') continue;
        foreach (COLUMNAS_RED as $campo => $nombres) {
            if (isset($mapa[$campo])) continue;
            if (in_array($clave, $nombres, true)) { $mapa[$campo] = $pos; break; }
        }
    }
    return $mapa;
}

function valorFila(array $fila, array $mapa, string $campo): string {
    if (!isset($mapa[$campo])) return '';
    return trim((string)($fila[$mapa[$campo]] ?? ''));
}

/*
   El nombre viene pegado en el Excel: "FW-Treck-LosAngeles" y la sucursal como
   "Los Angeles". Para comparar con las sucursales del sistema se dejan solo
   letras y números.
*/
function claveComparar(string $txt): string {
    return claveRotulo($txt);
}

/*
   Busca la sucursal del sistema que calce con lo que dice el Excel. Hay que dar
   tres vueltas porque la planilla las escribe a su manera:

     - "Treck Valle grande"  → sin el "Treck" de adelante calza con Valle Grande.
     - "Treck Sta Rosa"      → es la casa matriz, por la dirección.
     - "Santiago"            → también es la casa matriz.
*/
function calzarSucursal(string $delExcel, array $sucursales): string {
    $buscada = claveComparar($delExcel);
    if ($buscada === '') return '';

    $intentos = [$buscada];
    if (str_starts_with($buscada, 'treck')) $intentos[] = substr($buscada, 5);

    foreach ($intentos as $intento) {
        if ($intento === '') continue;

        /* Primero los nombres que son la misma sucursal escrita distinto. */
        foreach (SINONIMOS_SUCURSAL_RED as $alias => $oficial) {
            if (claveComparar($alias) === $intento) return $oficial;
        }

        foreach ($sucursales as $suc) {
            if (claveComparar($suc) === $intento) return $suc;
        }
    }
    return '';
}

/*
   QUÉ ES CADA EQUIPO
   La planilla no trae columna de tipo, así que se deduce del nombre y del modelo.
   Es una suposición: en la revisión se muestra qué tipo le puso a cada uno para
   que se pueda mirar antes de cargar, y después se corrige en la ficha. Si el
   Excel sí trae columna Tipo, esa manda y esto no se usa.
*/
function adivinarTipoRed(string $nombre, string $modelo, string $marca): string {
    $n = claveComparar($nombre);
    $m = claveComparar($modelo);
    $todo = $n . ' ' . $m . ' ' . claveComparar($marca);

    /* Punto de acceso: va primero porque los modelos Unifi son los más
       reconocibles y no se confunden con nada. Los "AC …" de Unifi (AC LR, AC Pro,
       AC Lite, AC Mesh) son todos antenas de wifi, igual que los U6 y U7. */
    if (preg_match('/^uap|^ac(lr|pro|lite|mesh|m|hd)|^u6|^u7|nanohd|flexhd|beaconhd/', $m)) return 'Punto de acceso';

    /* Los Dream Machine y compañía son la puerta de entrada, no un punto de acceso. */
    if (preg_match('/^udm|^udr|^uxg|edgerouter|mikrotik|^rb\d/', $m)) return 'Router';

    if (str_starts_with($n, 'fw') || preg_match('/fg\d|fortigate|fortiwifi/', $m)) return 'Firewall';

    if (str_starts_with($n, 'sw') ||
        preg_match('/usw|switch|ports|tlsg|sf300|sg\d|lgs|catalyst|gs\d{3}/', $m)) return 'Switch';

    if (preg_match('/prtg|observium|zabbix|wlc|cloudkey|unifios/', $todo)) return 'Monitoreo';
    if (preg_match('/ippbx|pbx|yeastar|s300|grandstream|central/', $todo)) return 'Central telefónica';
    if (preg_match('/router/', $todo)) return 'Router';
    if (preg_match('/ups|apc/', $todo)) return 'UPS';
    if (preg_match('/antena|starlink|airmax|litebeam/', $todo)) return 'Antena';

    return 'Equipo de red';
}

/* ¿Lo que dice la celda es una dirección web? */
function pareceUrl(string $txt): bool {
    $t = trim($txt);
    return $t !== '' && (preg_match('#^https?://#i', $t) === 1 || preg_match('#^www\.#i', $t) === 1);
}

/*
   Lo que ya está cargado, para comparar. La llave buena es serie + modelo; el
   nombre queda de respaldo para las filas que no traen serie.
*/
function claveSerieModelo(string $serie, string $modelo): string {
    $s = claveComparar($serie);
    return $s === '' ? '' : $s . '|' . claveComparar($modelo);
}

function equiposYaCargados(PDO $pdo): array {
    $porSerie = [];
    $porNombre = [];
    try {
        foreach ($pdo->query("SELECT id, nombre, numero_serie, modelo, sucursal, ip_gestion FROM redes_equipos") as $r) {
            $serie  = claveSerieModelo((string)($r['numero_serie'] ?? ''), (string)($r['modelo'] ?? ''));
            $nombre = claveComparar((string)($r['nombre'] ?? ''));
            if ($serie !== '')  $porSerie[$serie]   = $r;
            if ($nombre !== '') $porNombre[$nombre] = $r;
        }
    } catch (Throwable $e) { /* tabla nueva: no hay nada cargado */ }
    return ['serie' => $porSerie, 'nombre' => $porNombre];
}

/* Las mismas sucursales del resto del sistema, las de redes_lib.php. */
$sucursalesSistema = SUCURSALES_RED;

$mensaje = '';
$tipoMensaje = 'ok';
$revision = null;      /* lo que se leyó del archivo, listo para mostrar */

/* =========================================================
   PASO 1: se sube el archivo y se revisa, sin guardar nada
   ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'revisar') {
    $archivo = $_FILES['archivo'] ?? null;

    if (!$archivo || ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $mensaje = 'No llegó ningún archivo. Elige el CSV y vuelve a apretar Revisar.';
        $tipoMensaje = 'bad';
    } else {
        $contenido = normalizarTextoCsv((string)file_get_contents($archivo['tmp_name']));
        $lineas = preg_split('/\r\n|\r|\n/', $contenido);
        $lineas = array_values(array_filter($lineas, fn($l) => trim($l) !== ''));

        if (count($lineas) < 2) {
            $mensaje = 'El archivo no tiene filas: se necesita la línea de los títulos y al menos un equipo.';
            $tipoMensaje = 'bad';
        } else {
            $sep = separadorCsv($lineas[0]);
            $cabecera = str_getcsv($lineas[0], $sep);
            $mapa = mapearColumnasRed($cabecera);

            if (!isset($mapa['nombre']) && !isset($mapa['numero_serie'])) {
                $mensaje = 'No encontré la columna del nombre ni la del número de serie. ' .
                           'Los títulos que leí son: ' . implode(' · ', array_map('trim', $cabecera));
                $tipoMensaje = 'bad';
            } else {
                $yaCargados = equiposYaCargados($pdo);
                $nuevos = [];
                $repetidos = [];
                $problemas = [];
                $vistosEnArchivo = [];

                /*
                   En el Excel es normal dejar de repetir la sucursal cuando son
                   varias filas del mismo sitio. Se guarda la última que vino con
                   texto y las que lleguen en blanco la heredan, avisándolo en la
                   revisión para que se pueda mirar antes de cargar.
                */
                $ultimaSucursal = '';

                for ($i = 1; $i < count($lineas); $i++) {
                    $fila = str_getcsv($lineas[$i], $sep);

                    $eq = [
                        'nombre'         => valorFila($fila, $mapa, 'nombre'),
                        'ip_gestion'     => valorFila($fila, $mapa, 'ip_gestion'),
                        'marca'          => valorFila($fila, $mapa, 'marca'),
                        'modelo'         => valorFila($fila, $mapa, 'modelo'),
                        'numero_serie'   => valorFila($fila, $mapa, 'numero_serie'),
                        'firmware'       => valorFila($fila, $mapa, 'firmware'),
                        'usuario_acceso' => valorFila($fila, $mapa, 'usuario_acceso'),
                        'clave_acceso'   => valorFila($fila, $mapa, 'clave_acceso'),
                        'url_acceso'     => valorFila($fila, $mapa, 'url_acceso'),
                        'sucursal'       => valorFila($fila, $mapa, 'sucursal'),
                        'tipo_equipo'    => valorFila($fila, $mapa, 'tipo_equipo'),
                        'observaciones'  => valorFila($fila, $mapa, 'observaciones'),
                        'linea'          => $i + 1,
                    ];

                    /*
                       La columna Observaciones trae dos cosas mezcladas: en los
                       firewall es la dirección web y en el resto es una nota. Si
                       parece dirección web se va al campo de la URL, y si no, se
                       queda como observación.
                    */
                    if ($eq['url_acceso'] === '' && pareceUrl($eq['observaciones'])) {
                        $eq['url_acceso'] = $eq['observaciones'];
                        $eq['observaciones'] = '';
                    }

                    /* Si el Excel no trae columna de tipo, se deduce del nombre y
                       del modelo. Queda anotado para avisarlo en la revisión. */
                    $eq['tipo_adivinado'] = ($eq['tipo_equipo'] === '');
                    if ($eq['tipo_adivinado']) {
                        $eq['tipo_equipo'] = adivinarTipoRed($eq['nombre'], $eq['modelo'], $eq['marca']);
                    }
                    $eq['nivel'] = nivelPorTipoRed($eq['tipo_equipo']);

                    /* Si la fila no trae sucursal, se toma la de la fila de arriba. */
                    $eq['sucursal_heredada'] = false;
                    if ($eq['sucursal'] === '' && $ultimaSucursal !== '') {
                        $eq['sucursal'] = $ultimaSucursal;
                        $eq['sucursal_heredada'] = true;
                    } elseif ($eq['sucursal'] !== '') {
                        $ultimaSucursal = $eq['sucursal'];
                    }

                    /* La sucursal: se trata de calzar con las del sistema para no
                       terminar con "Copiapó" y "Copiapo" como dos cosas. */
                    $calce = calzarSucursal($eq['sucursal'], $sucursalesSistema);
                    $eq['sucursal_calzada'] = $calce !== '' ? $calce : $eq['sucursal'];
                    $eq['sucursal_desconocida'] = ($calce === '' && $eq['sucursal'] !== '');

                    /* Cuántas celdas trajo la fila: si vienen menos que los títulos,
                       el archivo cortó la fila y conviene decirlo con esas palabras. */
                    $eq['celdas'] = count($fila);
                    $eq['celdas_esperadas'] = count($cabecera);

                    if ($eq['nombre'] === '' && $eq['numero_serie'] === '') {
                        $eq['motivo'] = 'La fila no trae nombre ni número de serie: no hay con qué identificar el equipo.';
                        $problemas[] = $eq;
                        continue;
                    }
                    if ($eq['sucursal'] === '') {
                        $eq['motivo'] = $eq['celdas'] < $eq['celdas_esperadas']
                            ? 'La fila viene cortada: trae ' . $eq['celdas'] . ' columnas y los títulos son ' .
                              $eq['celdas_esperadas'] . ', así que no alcanza a llegar a la sucursal.'
                            : 'Falta la sucursal, y no hay ninguna fila antes con sucursal de la que copiarla.';
                        $problemas[] = $eq;
                        continue;
                    }

                    $claveSerie  = claveSerieModelo($eq['numero_serie'], $eq['modelo']);
                    $claveNombre = claveComparar($eq['nombre']);

                    /* Repetido dentro del mismo archivo. */
                    $claveArchivo = $claveSerie !== '' ? 's:' . $claveSerie : 'n:' . $claveNombre;
                    if (isset($vistosEnArchivo[$claveArchivo])) {
                        $eq['motivo'] = 'Esta misma fila viene dos veces en el archivo (la primera fue la línea ' .
                                        $vistosEnArchivo[$claveArchivo] . ').';
                        $problemas[] = $eq;
                        continue;
                    }
                    $vistosEnArchivo[$claveArchivo] = $eq['linea'];

                    /*
                       ¿Ya está en el sistema? Si la fila trae serie, manda la serie
                       y nada más: el nombre se repite a propósito en la planilla
                       (MonitorControl figura dos veces, un aparato con dos
                       servicios), y compararlo dejaría fuera al segundo.
                    */
                    $yaEsta = null;
                    if ($claveSerie !== '') {
                        if (isset($yaCargados['serie'][$claveSerie])) {
                            $yaEsta = $yaCargados['serie'][$claveSerie];
                            $eq['calzo_por'] = 'el número de serie';
                        }
                    } elseif ($claveNombre !== '' && isset($yaCargados['nombre'][$claveNombre])) {
                        $yaEsta = $yaCargados['nombre'][$claveNombre];
                        $eq['calzo_por'] = 'el nombre';
                    }

                    if ($yaEsta) {
                        $eq['ya_es'] = trim((string)($yaEsta['nombre'] ?? '')) !== ''
                            ? (string)$yaEsta['nombre']
                            : ('el equipo de ' . (string)($yaEsta['sucursal'] ?? 'sin sucursal'));
                        $repetidos[] = $eq;
                        continue;
                    }

                    $nuevos[] = $eq;
                }

                $revision = [
                    'nuevos'    => $nuevos,
                    'repetidos' => $repetidos,
                    'problemas' => $problemas,
                    'archivo'   => (string)($archivo['name'] ?? 'archivo.csv'),
                    'titulos'   => array_map('trim', $cabecera),
                    'leidas'    => array_keys($mapa),
                ];
            }
        }
    }
}

/* =========================================================
   PASO 2: se confirma y ahí sí se agregan
   ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'confirmar') {
    $porAgregar = json_decode((string)($_POST['datos'] ?? '[]'), true);
    if (!is_array($porAgregar) || !$porAgregar) {
        $mensaje = 'No quedó nada por agregar. Vuelve a subir el archivo.';
        $tipoMensaje = 'bad';
    } else {
        /* Se vuelve a leer lo que hay: entre la revisión y el confirmar puede
           haber cargado alguien más. */
        $yaCargados = equiposYaCargados($pdo);
        $agregados = 0;
        $saltados = 0;
        $errores = [];

        /* Si la tabla no tiene alguna columna, esto avisa en pantalla en vez de
           dejarla en blanco. */
        try {
            $ins = $pdo->prepare("
                INSERT INTO redes_equipos
                    (nombre, tipo_equipo, sucursal, nivel, marca, modelo, numero_serie, firmware,
                     ip_gestion, url_acceso, usuario_acceso, clave_acceso, observaciones)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
            ");
        } catch (Throwable $e) {
            $ins = null;
            $mensaje = 'No se pudo preparar la carga: ' . $e->getMessage();
            $tipoMensaje = 'bad';
        }

        foreach (($ins ? $porAgregar : []) as $eq) {
            $nombre = trim((string)($eq['nombre'] ?? ''));
            $serie  = trim((string)($eq['numero_serie'] ?? ''));
            $suc    = trim((string)($eq['sucursal_calzada'] ?? ($eq['sucursal'] ?? '')));

            if (($nombre === '' && $serie === '') || $suc === '') { $saltados++; continue; }

            /* La misma regla de la revisión: con serie manda la serie, sin serie
               manda el nombre. */
            $claveSerie  = claveSerieModelo($serie, (string)($eq['modelo'] ?? ''));
            $claveNombre = claveComparar($nombre);
            $repetido = $claveSerie !== ''
                ? isset($yaCargados['serie'][$claveSerie])
                : ($claveNombre !== '' && isset($yaCargados['nombre'][$claveNombre]));
            if ($repetido) { $saltados++; continue; }

            try {
                $ins->execute([
                    $nombre,
                    trim((string)($eq['tipo_equipo'] ?? 'Firewall')),
                    $suc,
                    (int)($eq['nivel'] ?? 2),
                    trim((string)($eq['marca'] ?? '')),
                    trim((string)($eq['modelo'] ?? '')),
                    $serie,
                    trim((string)($eq['firmware'] ?? '')),
                    trim((string)($eq['ip_gestion'] ?? '')),
                    trim((string)($eq['url_acceso'] ?? '')),
                    trim((string)($eq['usuario_acceso'] ?? '')),
                    trim((string)($eq['clave_acceso'] ?? '')),
                    trim((string)($eq['observaciones'] ?? '')),
                ]);
                $agregados++;

                /* Se anota al tiro para que no entre dos veces en la misma pasada. */
                if ($claveSerie !== '')  $yaCargados['serie'][$claveSerie]   = ['nombre' => $nombre];
                else if ($claveNombre !== '') $yaCargados['nombre'][$claveNombre] = ['nombre' => $nombre];
            } catch (Throwable $e) {
                $errores[] = ($nombre !== '' ? $nombre : $serie) . ': ' . $e->getMessage();
            }
        }

        /* Si no se pudo ni preparar la carga, el aviso de arriba es el que vale. */
        if ($ins) {
            $partes = [];
            $partes[] = $agregados === 1 ? 'Se agregó 1 equipo de red.' : 'Se agregaron ' . $agregados . ' equipos de red.';
            if ($saltados > 0) $partes[] = $saltados . ' se saltaron porque ya estaban o les faltaba un dato.';
            if ($errores)      $partes[] = 'Con error: ' . implode(' | ', array_slice($errores, 0, 3));

            $mensaje = implode(' ', $partes);
            $tipoMensaje = $errores ? 'bad' : 'ok';
        }
    }
}

/* Cuántos hay ahora, para mostrarlo arriba. */
$totalRed = 0;
try { $totalRed = (int)$pdo->query("SELECT COUNT(*) FROM redes_equipos")->fetchColumn(); } catch (Throwable $e) {}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Cargar equipos de red - Soporte IT</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/estilos.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root{--yellow:#ffc107;--bg:#f4f5f7;--line:#e5e7eb;--green:#16a34a;--red:#dc3545;}
        *{box-sizing:border-box}

        /*
           ESTA PÁGINA SE DESPLAZA
           css/estilos.css le pone al body "height:100vh; overflow:hidden", que sirve
           para las pantallas de listado —donde el que scrollea es el listado por
           dentro— pero acá deja todo lo que pasa de la primera pantalla sin forma de
           alcanzarlo: con noventa filas, la lista de los que tienen problema quedaba
           abajo y sin barra para bajar. Por eso se devuelve el desplazamiento normal.
        */
        html{height:auto !important}
        body{
            margin:0;background:var(--bg);color:#111;font-family:Arial,Helvetica,sans-serif;
            display:block !important;height:auto !important;min-height:100vh;overflow:auto !important;
        }
        .main-content{
            min-height:100vh;display:block !important;height:auto !important;overflow:visible !important;
        }
        .content{padding:22px 30px 60px;max-width:1180px}
        .alerta{margin:0 0 16px;background:#fff;border:1px solid #d1fae5;border-left:6px solid var(--green);border-radius:8px;padding:13px 16px;font-weight:900;color:#065f46;box-shadow:0 5px 14px rgba(0,0,0,.04)}
        .alerta.bad{border-color:#fecaca;border-left-color:var(--red);color:#991b1b}

        .caja{background:#fff;border:1px solid var(--line);border-radius:10px;box-shadow:0 6px 18px rgba(0,0,0,.04);margin-bottom:18px;overflow:hidden}
        .caja-head{min-height:60px;background:#111;color:#fff;border-top:5px solid var(--yellow);display:flex;align-items:center;justify-content:space-between;gap:14px;padding:13px 18px}
        .caja-head h2{margin:0;font-size:17px;font-weight:900;text-transform:uppercase;display:flex;align-items:center;gap:10px}
        .caja-head span{display:block;margin-top:4px;font-size:11.5px;color:#d1d5db;font-weight:800}
        .caja-body{padding:18px}

        .btn{height:40px;border:0;border-radius:8px;padding:0 16px;font-weight:900;text-transform:uppercase;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:8px;font-size:11.5px;white-space:nowrap;font-family:inherit}
        .btn.yellow{background:var(--yellow);color:#111}
        .btn.dark{background:#111;color:#fff}
        .btn.gray{background:#e5e7eb;color:#111}
        .btn.green{background:var(--green);color:#fff}
        .btn:hover{filter:brightness(.94)}

        input[type=file]{width:100%;height:44px;border:1px dashed #c4ccd6;border-radius:8px;padding:9px 12px;background:#fbfcfd;font-weight:800;font-family:inherit}

        .pasos{margin:0 0 16px;padding:0 0 0 20px;font-size:13px;font-weight:800;color:#374151;line-height:1.7}
        .pasos b{color:#111}
        .nota{font-size:12px;font-weight:800;color:#6b7280;line-height:1.6;margin:12px 0 0}

        .resumen{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:16px}
        .tarjeta-resumen{
            flex:1 1 190px;border:1px solid var(--line);border-radius:10px;padding:13px 15px;
            background:#fff;text-decoration:none;display:block;transition:.15s ease;
        }
        .tarjeta-resumen:hover{box-shadow:0 6px 16px rgba(0,0,0,.09);transform:translateY(-1px)}
        .tarjeta-resumen .n{font-size:26px;font-weight:900;line-height:1}
        .tarjeta-resumen .t{display:block;margin-top:5px;font-size:10.5px;font-weight:900;text-transform:uppercase;letter-spacing:.4px;color:#6b7280}
        .tarjeta-resumen.ok{border-left:5px solid var(--green)}
        .tarjeta-resumen.ok .n{color:#15803d}
        .tarjeta-resumen.ya{border-left:5px solid #64748b}
        .tarjeta-resumen.ya .n{color:#475569}
        .tarjeta-resumen.mal{border-left:5px solid var(--red)}
        .tarjeta-resumen.mal .n{color:#b91c1c}

        table{width:100%;border-collapse:collapse;font-size:12px}
        thead th{background:#111;color:#fff;height:30px;padding:4px 9px;font-size:10px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;text-align:left;border:1px solid #2b2b2b;border-bottom:2px solid var(--yellow);white-space:nowrap}
        tbody td{height:30px;padding:4px 9px;border:1px solid #e9edf2;font-weight:700;vertical-align:middle}
        tbody tr:nth-child(even){background:#fafbfc}
        .mono{font-family:Consolas,monospace;font-weight:800;font-size:11px}
        .vacio{color:#c4cad1}
        /* Amarillo, el color del sistema: nada de naranjos ni morados. */
        .aviso-suc{display:inline-flex;align-items:center;gap:5px;margin-left:6px;font-size:10px;font-weight:900;color:#8a6500}
        .suc-heredada{display:inline-flex;align-items:center;gap:4px;margin-left:6px;font-size:9.5px;font-weight:900;color:#0369a1;cursor:help}
        .tipo-supuesto{margin-left:5px;font-size:10px;color:#c8a200;cursor:help}
        .es-web{display:inline-flex;align-items:center;gap:5px;font-size:10.5px;font-weight:900;color:#0369a1;cursor:help}
        .motivo{color:#b91c1c;font-weight:800}
        /* Las listas scrollean dentro: con noventa filas, si no, la página se hace
           larguísima y las otras dos listas quedan fuera de la vista. */
        .tabla-scroll{
            overflow:auto;max-height:340px;border:1px solid var(--line);border-radius:8px;
            scrollbar-gutter:stable;
        }
        .tabla-scroll thead th{position:sticky;top:0;z-index:3}
        .grupo-titulo{margin:0 0 10px;font-size:12px;font-weight:900;text-transform:uppercase;letter-spacing:.4px;color:#111;border-left:4px solid var(--yellow);padding-left:9px;display:flex;align-items:center;gap:8px}
        /* El título del grupo con problemas va marcado en rojo. */
        .grupo-titulo.aviso{color:#b91c1c;border-left-color:var(--red)}
        .grupo-titulo.aviso i{color:var(--red)}
        .grupo{margin-bottom:20px}
        .acciones-final{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:6px}
    </style>
</head>
<body>
<?php include 'sidebar.php'; ?>

<main class="main-content">
    <section class="content">

        <?php if ($mensaje !== ''): ?>
            <div class="alerta <?= h($tipoMensaje) ?>"><?= h($mensaje) ?></div>
        <?php endif; ?>

        <div class="caja">
            <div class="caja-head">
                <div>
                    <h2><i class="fas fa-file-csv"></i> Cargar equipos de red del Excel</h2>
                    <span>Hoy hay <?= (int)$totalRed ?> equipo(s) cargado(s). Nada se guarda hasta que lo confirmes.</span>
                </div>
                <a class="btn yellow" href="redes.php"><i class="fas fa-arrow-left"></i> Volver al listado</a>
            </div>
            <div class="caja-body">
                <ol class="pasos">
                    <li>En Excel: <b>Archivo → Guardar como → CSV (delimitado por comas)</b>.</li>
                    <li>Elige el archivo acá abajo y aprieta <b>Revisar archivo</b>.</li>
                    <li>Mira las tres listas que aparecen y recién ahí aprieta <b>Agregar los que faltan</b>.</li>
                </ol>

                <form method="POST" enctype="multipart/form-data">
                    <input type="hidden" name="accion" value="revisar">
                    <label for="archivo">El archivo</label>
                    <input type="file" name="archivo" id="archivo" accept=".csv,.txt" required>
                    <p class="nota">
                        La primera línea tiene que ser la de los títulos. Se leen
                        <b>hostname, IP, marca, modelo, serial, versión, user, pass, observaciones y ubicación</b>;
                        no importa el orden ni si están escritas con mayúsculas o tildes.
                        Para saber si un equipo ya está se compara el <b>número de serie junto con el modelo</b>,
                        y si la fila no trae serie, el <b>nombre</b>.
                    </p>
                    <p class="nota">
                        Tres cosas que el sistema resuelve solo, y que conviene mirar en la revisión:
                        si el Excel no trae columna de <b>tipo</b>, lo deduce del nombre y del modelo
                        (FW-… es firewall, SW-… es switch, los UAP y AC-LR son puntos de acceso) y lo marca con
                        <i class="fas fa-wand-magic-sparkles tipo-supuesto"></i>;
                        de <b>Observaciones</b>, si la celda es una dirección web se guarda como acceso, y si no, queda como nota;
                        y si una fila viene <b>sin ubicación</b>, toma la de la fila de arriba y lo avisa con
                        <span class="suc-heredada"><i class="fas fa-arrow-turn-up"></i> de la fila de arriba</span>.
                    </p>
                    <div class="acciones-final">
                        <button type="submit" class="btn dark"><i class="fas fa-magnifying-glass"></i> Revisar archivo</button>
                    </div>
                </form>
            </div>
        </div>

        <?php if ($revision !== null): ?>
        <div class="caja">
            <div class="caja-head">
                <div>
                    <h2><i class="fas fa-list-check"></i> Lo que dice el archivo</h2>
                    <span><?= h($revision['archivo']) ?> · columnas leídas: <?= h(implode(', ', $revision['leidas'])) ?></span>
                </div>
            </div>
            <div class="caja-body">

                <?php /* Las tres tarjetas llevan a su lista: se aprieta el número y baja
                         directo, sin tener que pasar por las noventa filas. */ ?>
                <div class="resumen">
                    <a class="tarjeta-resumen ok" href="#grupo-nuevos">
                        <div class="n"><?= count($revision['nuevos']) ?></div>
                        <span class="t">Faltan: se van a agregar</span>
                    </a>
                    <a class="tarjeta-resumen ya" href="#grupo-repetidos">
                        <div class="n"><?= count($revision['repetidos']) ?></div>
                        <span class="t">Ya están cargados</span>
                    </a>
                    <a class="tarjeta-resumen mal" href="#grupo-problemas">
                        <div class="n"><?= count($revision['problemas']) ?></div>
                        <span class="t">Con problema: no se cargan</span>
                    </a>
                </div>

                <?php /*
                   LOS QUE TIENEN PROBLEMA VAN PRIMERO
                   Antes iban al final, después del listado de los que faltan, y con
                   noventa filas de por medio no se veían. Lo que está mal se mira
                   antes de apretar Agregar, no después.
                */ ?>
                <?php if ($revision['problemas']): ?>
                <div class="grupo" id="grupo-problemas">
                    <h3 class="grupo-titulo aviso">
                        <i class="fas fa-triangle-exclamation"></i>
                        Con problema: estos <?= count($revision['problemas']) ?> no se cargan
                    </h3>
                    <div class="tabla-scroll">
                        <table>
                            <thead><tr>
                                <th style="width:52px;">Línea</th>
                                <th style="width:20%;">Qué le pasa</th>
                                <th>Nombre</th><th>Modelo</th><th>Serie</th><th>Sucursal</th><th>Observaciones</th>
                            </tr></thead>
                            <tbody>
                            <?php foreach ($revision['problemas'] as $eq): ?>
                                <tr>
                                    <td><b><?= (int)$eq['linea'] ?></b></td>
                                    <td class="motivo"><?= h($eq['motivo'] ?? '') ?></td>
                                    <td><?= $eq['nombre'] !== '' ? h($eq['nombre']) : '<span class="vacio">(vacío)</span>' ?></td>
                                    <td><?= $eq['modelo'] !== '' ? h($eq['modelo']) : '<span class="vacio">(vacío)</span>' ?></td>
                                    <td class="mono"><?= $eq['numero_serie'] !== '' ? h($eq['numero_serie']) : '<span class="vacio">(vacío)</span>' ?></td>
                                    <td><?= $eq['sucursal'] !== '' ? h($eq['sucursal']) : '<span class="vacio">(vacío)</span>' ?></td>
                                    <td><?= $eq['observaciones'] !== '' ? h($eq['observaciones']) : '<span class="vacio">—</span>' ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="nota">
                        <b>La columna "Línea" es la fila del Excel</b>, así la encuentras al tiro.
                        Arregla lo que falta ahí, guarda de nuevo como CSV y sube el archivo completo otra vez:
                        los que ya cargaste no se repiten, solo entrarán estos.
                    </p>
                </div>
                <?php endif; ?>

                <?php if ($revision['nuevos']): ?>
                <div class="grupo" id="grupo-nuevos">
                    <h3 class="grupo-titulo">Los que faltan (<?= count($revision['nuevos']) ?>)</h3>
                    <div class="tabla-scroll">
                        <table>
                            <thead><tr>
                                <th style="width:36px;">#</th>
                                <th>Nombre</th><th>Tipo</th><th>Sucursal</th><th>Marca</th><th>Modelo</th>
                                <th>IP</th><th>Serie</th><th>Versión</th><th>Usuario</th><th>Clave</th>
                                <th>Observaciones</th>
                            </tr></thead>
                            <tbody>
                            <?php $nN = 0; foreach ($revision['nuevos'] as $eq): $nN++; ?>
                                <tr>
                                    <td><?= $nN ?></td>
                                    <td><b><?= $eq['nombre'] !== '' ? h($eq['nombre']) : '<span class="vacio">—</span>' ?></b></td>
                                    <td>
                                        <?= h($eq['tipo_equipo']) ?>
                                        <?php if (!empty($eq['tipo_adivinado'])): ?>
                                            <i class="fas fa-wand-magic-sparkles tipo-supuesto" title="El Excel no trae columna de tipo: este lo deduje del nombre y del modelo. Se puede corregir en la ficha."></i>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?= h($eq['sucursal_calzada']) ?>
                                        <?php if (!empty($eq['sucursal_heredada'])): ?>
                                            <span class="suc-heredada" title="La fila venía sin sucursal en el Excel: se tomó la de la fila de arriba."><i class="fas fa-arrow-turn-up"></i> de la fila de arriba</span>
                                        <?php endif; ?>
                                        <?php if ($eq['sucursal_desconocida']): ?>
                                            <span class="aviso-suc" title="Esta sucursal no está en la lista del sistema; se guarda como viene en el Excel."><i class="fas fa-triangle-exclamation"></i> nueva</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= $eq['marca'] !== '' ? h($eq['marca']) : '<span class="vacio">—</span>' ?></td>
                                    <td><?= $eq['modelo'] !== '' ? h($eq['modelo']) : '<span class="vacio">—</span>' ?></td>
                                    <td class="mono"><?= $eq['ip_gestion'] !== '' ? h($eq['ip_gestion']) : '<span class="vacio">—</span>' ?></td>
                                    <td class="mono"><?= $eq['numero_serie'] !== '' ? h($eq['numero_serie']) : '<span class="vacio">—</span>' ?></td>
                                    <td class="mono"><?= $eq['firmware'] !== '' ? h($eq['firmware']) : '<span class="vacio">—</span>' ?></td>
                                    <td><?= $eq['usuario_acceso'] !== '' ? h($eq['usuario_acceso']) : '<span class="vacio">—</span>' ?></td>
                                    <td><?= $eq['clave_acceso'] !== '' ? h($eq['clave_acceso']) : '<span class="vacio">—</span>' ?></td>
                                    <td title="<?= h($eq['observaciones'] . ($eq['url_acceso'] !== '' ? ' · web: ' . $eq['url_acceso'] : '')) ?>">
                                        <?php if ($eq['url_acceso'] !== ''): ?>
                                            <span class="es-web" title="<?= h($eq['url_acceso']) ?>"><i class="fas fa-globe"></i> dirección web</span>
                                        <?php elseif ($eq['observaciones'] !== ''): ?>
                                            <?= h($eq['observaciones']) ?>
                                        <?php else: ?>
                                            <span class="vacio">—</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <form method="POST" class="acciones-final"
                          onsubmit="return confirm('Se van a agregar <?= count($revision['nuevos']) ?> equipo(s) de red. ¿Seguir?');">
                        <input type="hidden" name="accion" value="confirmar">
                        <input type="hidden" name="datos" value="<?= h(json_encode($revision['nuevos'], JSON_UNESCAPED_UNICODE)) ?>">
                        <button type="submit" class="btn green">
                            <i class="fas fa-check"></i> Agregar los <?= count($revision['nuevos']) ?> que faltan
                        </button>
                        <a class="btn gray" href="redes_carga.php">Cancelar</a>
                    </form>
                </div>
                <?php endif; ?>

                <?php if ($revision['repetidos']): ?>
                <div class="grupo" id="grupo-repetidos">
                    <h3 class="grupo-titulo">Los que ya están cargados (<?= count($revision['repetidos']) ?>)</h3>
                    <div class="tabla-scroll">
                        <table>
                            <thead><tr>
                                <th style="width:36px;">#</th><th>Nombre en el Excel</th><th>Serie</th>
                                <th>Calzó por</th><th>Ya está como</th>
                            </tr></thead>
                            <tbody>
                            <?php $nR = 0; foreach ($revision['repetidos'] as $eq): $nR++; ?>
                                <tr>
                                    <td><?= $nR ?></td>
                                    <td><b><?= $eq['nombre'] !== '' ? h($eq['nombre']) : '<span class="vacio">—</span>' ?></b></td>
                                    <td class="mono"><?= $eq['numero_serie'] !== '' ? h($eq['numero_serie']) : '<span class="vacio">—</span>' ?></td>
                                    <td><?= h($eq['calzo_por'] ?? '') ?></td>
                                    <td><?= h($eq['ya_es'] ?? '') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="nota">A estos no se les toca nada. Si cambió el firmware o la clave, se edita desde la ficha en el listado.</p>
                </div>
                <?php endif; ?>

                <?php if (!$revision['nuevos'] && !$revision['problemas']): ?>
                    <p class="nota"><b>No hay nada nuevo por cargar:</b> todos los equipos del archivo ya están en el sistema.</p>
                <?php endif; ?>

            </div>
        </div>
        <?php endif; ?>

    </section>
</main>
</body>
</html>
