<?php
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);
set_time_limit(0);
date_default_timezone_set('America/Santiago');

function fechaHoraChile($formato = 'd-m-Y H:i') {
    return (new DateTime('now', new DateTimeZone('America/Santiago')))->format($formato);
}

/*
    revisar_toner_bajo.php
    Revisa impresoras Ricoh por IP + HH, detecta tóner <= 50%, guarda cache
    y envía correo de alerta por SMTP Outlook/Microsoft 365.

    Uso prueba en navegador:
    http://localhost/soporte/revisar_toner_bajo.php?probar=1

    Uso prueba enviando correo:
    http://localhost/soporte/revisar_toner_bajo.php?probar=1&enviar=1

    Uso automático Windows:
    C:\xampp\php\php.exe C:\xampp\htdocs\soporte\revisar_toner_bajo.php
*/

require __DIR__ . '/conexion.php';
if (is_file(__DIR__ . '/config_correo.php')) {
    require_once __DIR__ . '/config_correo.php';
}

/* CONFIG_OUTLOOK_SOPORTE_TRECK_2026_06_03 */

// =========================================================
// CONFIGURACIÓN DE CORREO
// =========================================================
// Usa el mismo remitente configurado para contratos, licencias y actas.
// Archivo esperado: C:\xampp\htdocs\soporte\config_correo.php
$SMTP_HOST = defined('SMTP_HOST') ? SMTP_HOST : 'smtp.office365.com';
$SMTP_PORT = defined('SMTP_PORT') ? (int)SMTP_PORT : 587;
$SMTP_USER = defined('SMTP_USER') ? SMTP_USER : '';
$SMTP_PASS = defined('SMTP_PASS') ? SMTP_PASS : '';

$MAIL_FROM = defined('SMTP_FROM') ? SMTP_FROM : $SMTP_USER;
$MAIL_FROM_NAME = defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'Soporte TI - Treck S.A.';

// Correo de respaldo si una sucursal aún no está configurada en toner_destinatarios_sucursal.
$MAIL_TO = [
    'soporte@treck.cl'
];

// Tóner igual o menor a este valor genera alerta.
$UMBRAL_TONER = 50;

// Si está en true, guarda resultados en toner_cache.json para que impresoras.php tenga memoria.
$GUARDAR_CACHE = true;

// Si está en true, no manda el mismo HH dos veces el mismo día.
$EVITAR_REPETIDOS_DIA = true;

// =========================================================
// MODO PRUEBAS POR SUCURSAL / TODAS LAS SUCURSALES
// =========================================================
// Para probar una sucursal:
// revisar_toner_bajo.php?probar=1&enviar=1&sucursal=Antofagasta
//
// Para probar TODAS las sucursales en un solo proceso:
// revisar_toner_bajo.php?probar=1&enviar=1&todas=1
//
// IMPORTANTE: en modo pruebas todos los correos llegan a soporte@treck.cl,
// pero cada correo se arma separado por sucursal y usa las credenciales
// Dimacofi de esa sucursal.
$MODO_TODAS_SUCURSALES = (php_sapi_name() === 'cli')
    || (php_sapi_name() !== 'cli' && isset($_GET['todas']))
    || (php_sapi_name() === 'cli' && in_array('--todas', $argv ?? [], true));

$ENVIAR_SOLO_A_SOPORTE = false;
$SUCURSAL_PRUEBA_CORREO = (!$MODO_TODAS_SUCURSALES && php_sapi_name() !== 'cli' && isset($_GET['sucursal']) && trim($_GET['sucursal']) !== '')
    ? trim($_GET['sucursal'])
    : ($MODO_TODAS_SUCURSALES ? '' : 'Casa Matriz');


// =========================================================
// MODO DE EJECUCIÓN
// =========================================================
$es_cli = (php_sapi_name() === 'cli');
$args = $es_cli ? ($argv ?? []) : [];

$modo_prueba = (!$es_cli && isset($_GET['probar'])) || ($es_cli && in_array('--probar', $args, true));
$enviar_desde_web = (!$es_cli && isset($_GET['enviar']));
// MODO PRUEBAS: se permite reenviar desde navegador.
$forzar_envio = (!$es_cli && isset($_GET['forzar'])) || ($es_cli && in_array('--forzar', $args, true));
$forzar_web_ignorado = false;

// En CLI se asume ejecución automática y se envía correo si hay alertas.
$debe_enviar_correo = $es_cli || $enviar_desde_web;
$solo_correo = (!$es_cli && isset($_GET['solo_correo'])) || ($es_cli && in_array('--solo-correo', $args, true));
$limite_prueba = (!$es_cli && isset($_GET['limite'])) ? max(0, intval($_GET['limite'])) : 0;

// PRUEBA: si se indica ?test_correo=alguien@treck.cl, el correo se envía SOLO a esa
// dirección (nunca a la sucursal) y no se registra como alerta enviada, para no
// bloquear el envío real posterior.
$correo_prueba = (!$es_cli && isset($_GET['test_correo'])) ? trim((string)$_GET['test_correo']) : '';
if ($correo_prueba !== '' && !filter_var($correo_prueba, FILTER_VALIDATE_EMAIL)) $correo_prueba = '';


// =========================================================
// MODO PRUEBAS: SIN BLOQUEO ANTI-DUPLICADO
// =========================================================
// En esta versión NO se usa archivo .lock ni bloqueo por día,
// para que puedas reenviar correos varias veces mientras haces pruebas.
// Para producción conviene volver a activar bloqueo y evitar repetidos.

// =========================================================
// DESTINATARIOS Y CREDENCIALES DIMACOFI POR SUCURSAL
// =========================================================
function normalizarSucursalClave($valor) {
    $txt = trim((string)$valor);
    if ($txt === '') return '';
    if (stripos($txt, 'Casa Matriz') === 0) $txt = 'Casa Matriz';
    if (stripos($txt, 'CD Valle Grande') === 0 || stripos($txt, 'Centro de Distribucion') === 0 || stripos($txt, 'Centro de Distribución') === 0) $txt = 'Valle Grande';
    $txt = mb_strtolower($txt, 'UTF-8');
    $txt = strtr($txt, [
        'á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n',
        'Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ú'=>'u','Ñ'=>'n'
    ]);
    return preg_replace('/\s+/', ' ', $txt);
}

function asegurarTablaDestinatariosToner(PDO $pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS toner_destinatarios_sucursal (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sucursal VARCHAR(150) NOT NULL,
        correo_alerta VARCHAR(255) NOT NULL,
        correo_acceso VARCHAR(255) NOT NULL,
        clave_acceso VARCHAR(255) NOT NULL,
        direccion_impresoras VARCHAR(255) NULL,
        link_solicitud VARCHAR(255) NULL,
        activo TINYINT(1) NOT NULL DEFAULT 1,
        creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_sucursal_toner (sucursal)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $link = 'https://soportedimacoficl.custhelp.com/app/sv/supplier/form';
    $semillas = [
        ['Casa Matriz', 'soporte@treck.cl', 'admin@treck.cl', 'Dimacofi1+', 'Casa Matriz', $link],
        ['Valle Grande', 'soporte@treck.cl', 'admin@treck.cl', 'Dimacofi1+', 'Valle Grande', $link],
        ['Antofagasta', 'antofagasta@treck.cl', 'antofagasta@treck.cl', 'Diamcofi_Antofagasta', 'Calle El Coigüe Nº 547. Antofagasta', $link],
        ['Arica', 'arica@treck.cl', 'arica@treck.cl', 'Diamcofi_Arica', 'Santa María Nº 1115. Arica', $link],
        ['Calama', 'calama@treck.cl', 'calama@treck.cl', 'Diamcofi_Calama', 'Aconcagua Nº 2690. Calama', $link],
        ['Concepcion', 'concepcion@treck.cl', 'concepcion@treck.cl', 'Diamcofi_Concepción', 'Av. Comodoro Parraguez Nº 3054. Concepción', $link],
        ['Copiapo', 'copiapo@treck.cl', 'copiapo@treck.cl', 'Diamcofi_Copiapo', 'Av. Panamericana Acceso Sur Nº 200 local A-15. Copiapó', $link],
        ['Iquique', 'iquique@treck.cl', 'iquique@treck.cl', 'Diamcofi_Iquique', 'Calle Anutegui Nº 65. Iquique', $link],
        ['Los Angeles', 'losangeles@treck.cl', 'losangeles@treck.cl', 'Diamcofi_Losangeles', 'Av. Las Industrias Nº 10445, Local 4. Los Ángeles', $link],
        ['Puerto Montt', 'puertomontt@treck.cl', 'puertomontt@treck.cl', 'Diamcofi_Puertomontt', 'Calle Palermo Nº 211, Bodega 9, Parque Ind. San Andrés. Puerto Montt', $link],
        ['Punta Arenas', 'puntarenas@treck.cl', 'puntarenas@treck.cl', 'Diamcofi_Puntarenas', 'Av. Enrique Abello Nº 01249. Punta Arenas', $link],
        ['Quilicura', 'quilicura@treck.cl', 'admin@treck.cl', 'Dimacofi1+', 'Av. El Roble Nº 970, Lampa', $link],
        ['Rancagua', 'rancagua@treck.cl', 'rancagua@treck.cl', 'Diamcofi_Rancagua', 'Av. Cachapoal Nº 1179, Sitio 21-B, Condominio Ind. Siglo XXI. Rancagua', $link],
        ['Salamanca', 'salamanca@treck.cl', 'salamanca@treck.cl', 'Diamcofi_Salamanca', 'Calle Blas Vial Nº 100. Salamanca', $link],
        ['Talca', 'talca@treck.cl', 'talca@treck.cl', 'Diamcofi_Talca', 'Calle Siete Oriente Nº 1599, Esquina 5 Norte. Talca', $link],
        ['Temuco', 'temuco@treck.cl', 'temuco@treck.cl', 'Diamcofi_Temuco', 'Av. Las Rosas 104, Población Imperial. Temuco', $link],
        ['Viña del Mar', 'vinadelmar@treck.cl', 'vinadelmar@treck.cl', 'Diamcofi_Viña', 'Calle Limache Nº 132, Sector El Salto. Viña del Mar', $link],
        ['La Serena', 'laserena@treck.cl', 'laserena@treck.cl', 'Diamcofi_Serena', '', $link],
    ];

    $stmt = $pdo->prepare("INSERT INTO toner_destinatarios_sucursal
        (sucursal, correo_alerta, correo_acceso, clave_acceso, direccion_impresoras, link_solicitud, activo)
        VALUES (?, ?, ?, ?, ?, ?, 1)
        ON DUPLICATE KEY UPDATE
            correo_alerta = VALUES(correo_alerta),
            correo_acceso = VALUES(correo_acceso),
            clave_acceso = VALUES(clave_acceso),
            direccion_impresoras = VALUES(direccion_impresoras),
            link_solicitud = VALUES(link_solicitud),
            activo = 1");
    foreach ($semillas as $s) {
        $stmt->execute($s);
    }
}

function cargarDestinatariosToner(PDO $pdo, array $fallbackTo) {
    asegurarTablaDestinatariosToner($pdo);
    $map = [];
    $stmt = $pdo->query("SELECT sucursal, correo_alerta, correo_acceso, clave_acceso, direccion_impresoras, link_solicitud
                         FROM toner_destinatarios_sucursal
                         WHERE activo = 1");
    while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $key = normalizarSucursalClave($r['sucursal'] ?? '');
        if ($key === '') continue;
        $map[$key] = [
            'sucursal' => trim((string)($r['sucursal'] ?? '')),
            'correo_alerta' => trim((string)($r['correo_alerta'] ?? '')),
            'correo_acceso' => trim((string)($r['correo_acceso'] ?? '')),
            'clave_acceso' => trim((string)($r['clave_acceso'] ?? '')),
            'direccion_impresoras' => trim((string)($r['direccion_impresoras'] ?? '')),
            'link_solicitud' => trim((string)($r['link_solicitud'] ?? '')),
        ];
    }
    $map['__fallback__'] = [
        'sucursal' => 'Sin configuración',
        'correo_alerta' => implode(',', $fallbackTo),
        'correo_acceso' => 'admin@treck.cl',
        'clave_acceso' => 'Dimacofi1+',
        'direccion_impresoras' => '',
        'link_solicitud' => 'https://soportedimacoficl.custhelp.com/app/sv/supplier/form',
    ];
    return $map;
}

function obtenerConfigSucursal(array $destinatarios, $sucursal) {
    $key = normalizarSucursalClave($sucursal);
    return $destinatarios[$key] ?? $destinatarios['__fallback__'];
}

function listaCorreos($valor) {
    $parts = preg_split('/[;,]+/', (string)$valor);
    $out = [];
    foreach ($parts as $p) {
        $p = trim($p);
        if ($p !== '' && filter_var($p, FILTER_VALIDATE_EMAIL)) $out[] = $p;
    }
    return array_values(array_unique($out));
}

function destinoAlertaToner(array $alerta, array $credSucursal, array $fallbackTo) {
    $sucursal = trim((string)($alerta['sucursal'] ?? ''));
    $ubicacion = trim((string)($alerta['ubicacion'] ?? ''));
    $sucursalKey = normalizarSucursalClave($sucursal);
    $ubicacionKey = normalizarSucursalClave($ubicacion);

    if ($sucursalKey === normalizarSucursalClave('Valle Grande')) {
        return [
            'key' => 'valle-grande',
            'sucursal' => 'Valle Grande',
            'detalle' => 'Valle Grande',
            'correos' => [
                'fernanda.garrido@treck.cl',
                'yudinis.orrego@treck.cl',
                'mireya.jimenez@treck.cl',
                'evelyn.reyes@treck.cl',
            ],
        ];
    }

    if ($sucursalKey === normalizarSucursalClave('Casa Matriz')) {
        if (strpos($ubicacionKey, 'taller corporativo') !== false) {
            return [
                'key' => 'casa-matriz-taller-corporativo',
                'sucursal' => 'Casa Matriz',
                'detalle' => 'Taller Corporativo',
                'correos' => [
                    'despachocorporativo@treck.cl',
                    'bodegacorporativo@treck.cl',
                    'pedro.villanueva@treck.cl',
                ],
            ];
        }

        if (strpos($ubicacionKey, 'despacho') !== false) {
            return [
                'key' => 'casa-matriz-despacho',
                'sucursal' => 'Casa Matriz',
                'detalle' => 'Despacho',
                'correos' => [
                    'roberto.zamorano@treck.cl',
                ],
            ];
        }

        return [
            'key' => 'casa-matriz-sin-asignacion',
            'sucursal' => 'Casa Matriz',
            'detalle' => 'Sin asignación específica',
            'correos' => [
                'manuel.hidalgo@treck.cl',
                'benjamin.henriquez@treck.cl',
            ],
        ];
    }

    $correos = listaCorreos($credSucursal['correo_alerta'] ?? '');
    if (empty($correos)) $correos = $fallbackTo;

    return [
        'key' => normalizarSucursalClave($credSucursal['sucursal'] ?: $sucursal),
        'sucursal' => $credSucursal['sucursal'] ?: $sucursal,
        'detalle' => $credSucursal['sucursal'] ?: $sucursal,
        'correos' => $correos,
    ];
}

// =========================================================
// FUNCIONES BASE: LECTURA TÓNER / CONTADOR RICOH
// =========================================================
function normalizarHHParaComparar($valor) {
    return preg_replace('/\D+/', '', (string)$valor);
}

function validarIpCorrespondeHH($ip, $expected_hh) {
    $expected_hh_norm = normalizarHHParaComparar($expected_hh);

    if ($ip === '' || $expected_hh_norm === '') {
        return false;
    }

    $rutas_identidad = [
        '/web/guest/es/websys/webArch/topPage.cgi',
        '/web/guest/en/websys/webArch/topPage.cgi',
        '/web/guest/es/websys/webArch/mainFrame.cgi',
        '/web/guest/en/websys/webArch/mainFrame.cgi',
        '/'
    ];

    foreach ($rutas_identidad as $ruta) {
        $ch_id = curl_init('http://' . $ip . $ruta);
        curl_setopt($ch_id, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch_id, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch_id, CURLOPT_TIMEOUT, 3);
        curl_setopt($ch_id, CURLOPT_CONNECTTIMEOUT, 1);
        curl_setopt($ch_id, CURLOPT_NOSIGNAL, true);
        curl_setopt($ch_id, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch_id, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch_id, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');

        $html_id = curl_exec($ch_id);
        $code_id = curl_getinfo($ch_id, CURLINFO_HTTP_CODE);
        curl_close($ch_id);

        if ($code_id == 200 && $html_id) {
            if (strpos(normalizarHHParaComparar($html_id), $expected_hh_norm) !== false) {
                return true;
            }
        }
    }

    return false;
}

function leerTonerContadorImpresora($ip, $expected_hh) {
    $ip = trim((string)$ip);
    $expected_hh = trim((string)$expected_hh);

    if ($ip === '') {
        return [
            'estado' => 'Offline',
            'porcentaje' => null,
            'contador' => 'N/A',
            'sistema' => 'N/A',
            'validacion' => 'SIN_IP'
        ];
    }

    if ($expected_hh !== '' && !validarIpCorrespondeHH($ip, $expected_hh)) {
        return [
            'estado' => 'Offline',
            'porcentaje' => null,
            'contador' => 'N/A',
            'sistema' => 'N/A',
            'validacion' => 'IP_NO_CORRESPONDE_HH'
        ];
    }

    $rutas = [
        '/web/guest/es/websys/webArch/getStatus.cgi',
        '/web/guest/en/websys/webArch/getStatus.cgi',
        '/web/guest/es/websys/status/getUnificationCounter.cgi',
        '/web/guest/es/websys/webArch/topPage.cgi',
        '/'
    ];

    $estado_texto = 'Offline';
    $contador_texto = 'N/A';
    $sistema_texto = 'Desconocido';

    $toner_encontrado = false;
    $contador_encontrado = false;
    $sistema_encontrado = false;
    $porcentaje_real = null;

    foreach ($rutas as $path) {
        $url = 'http://' . $ip . $path;

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
        curl_setopt($ch, CURLOPT_NOSIGNAL, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36');

        $html = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code == 200 && $html) {
            if ($estado_texto === 'Offline') $estado_texto = 'Error Lectura';

            if (!$toner_encontrado) {
                $es_porcentaje_directo = false;
                $encontrado = preg_match('/class="tonerArea"[^>]*>\s*<img[^>]+width="(\d+)"/is', $html, $matches);
                if (!$encontrado) $encontrado = preg_match('/deviceStTnB[a-zA-Z0-9_.]*?width="(\d+)"/is', $html, $matches);
                if (!$encontrado) {
                    $encontrado = preg_match('/alt="\s*(\d{1,3})\s*%"/is', $html, $matches);
                    if ($encontrado) $es_porcentaje_directo = true;
                }

                if ($encontrado) {
                    $valor = intval($matches[1]);
                    $porcentaje_real = $es_porcentaje_directo ? $valor : round(($valor / 160) * 100);
                    if ($porcentaje_real > 100) $porcentaje_real = 100;
                    if ($porcentaje_real < 0) $porcentaje_real = 0;
                    $estado_texto = $porcentaje_real . '%';
                    $toner_encontrado = true;
                }
            }

            $texto_plano = strip_tags(html_entity_decode($html));
            $texto_plano_limpio = preg_replace('/\s+/', ' ', $texto_plano);

            if (!$contador_encontrado) {
                if (preg_match('/(?:Contador total|Total counter|Total)\s*:\s*(\d+)/i', $texto_plano_limpio, $matches)) {
                    $contador_texto = $matches[1];
                    $contador_encontrado = true;
                }
            }

            if (!$sistema_encontrado) {
                if (preg_match('/(?:Sistema|System)\s+(.{1,50}?)\s+(?:Tóner|Toner)/i', $texto_plano_limpio, $matchSys)) {
                    $sys_val = trim(ltrim(trim($matchSys[1]), ':> -'));
                    if ($sys_val !== '') {
                        $sistema_texto = $sys_val;
                        $sistema_encontrado = true;
                    }
                }
            }

            if ($toner_encontrado && $contador_encontrado && $sistema_encontrado) break;
        }
    }

    return [
        'estado' => $estado_texto,
        'porcentaje' => $porcentaje_real,
        'contador' => $contador_texto,
        'sistema' => $sistema_texto,
        'validacion' => 'OK'
    ];
}

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function limpiarNumero($valor) {
    $txt = trim((string)$valor);
    if ($txt === '' || strtoupper($txt) === 'N/A') return 'N/A';
    if (!is_numeric($txt)) return $txt;
    /* Solo el número, sin puntos de miles: se copia tal cual al formulario de
       Dimacofi, que no acepta "171.943". */
    return (string)(int)$txt;
}

// =========================================================
// SMTP OUTLOOK / MICROSOFT 365 SIN LIBRERÍAS EXTERNAS
// =========================================================
function smtpLeer($fp) {
    $data = '';
    while ($line = fgets($fp, 515)) {
        $data .= $line;
        if (strlen($line) >= 4 && $line[3] === ' ') break;
    }
    return $data;
}

function smtpCmd($fp, $cmd, array $codigos_ok) {
    fwrite($fp, $cmd . "\r\n");
    $resp = smtpLeer($fp);
    $code = intval(substr($resp, 0, 3));
    if (!in_array($code, $codigos_ok, true)) {
        throw new Exception('SMTP error con comando [' . $cmd . ']: ' . trim($resp));
    }
    return $resp;
}

function encodeHeader($text) {
    return '=?UTF-8?B?' . base64_encode($text) . '?=';
}

function smtpEnviarCorreo($host, $port, $user, $pass, $from, $fromName, array $toList, $subject, $htmlBody, $textBody = '') {
    if ($user === '' || $pass === '' || $pass === 'PON_AQUI_LA_CLAVE') {
        throw new Exception('Falta configurar SMTP_USER / SMTP_PASS en revisar_toner_bajo.php');
    }

    $fp = fsockopen($host, $port, $errno, $errstr, 30);
    if (!$fp) {
        throw new Exception("No se pudo conectar a SMTP: $errstr ($errno)");
    }

    stream_set_timeout($fp, 30);
    $banner = smtpLeer($fp);
    if (intval(substr($banner, 0, 3)) !== 220) {
        fclose($fp);
        throw new Exception('SMTP no respondió 220: ' . trim($banner));
    }

    smtpCmd($fp, 'EHLO localhost', [250]);
    smtpCmd($fp, 'STARTTLS', [220]);

    if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
        fclose($fp);
        throw new Exception('No se pudo iniciar TLS con SMTP.');
    }

    smtpCmd($fp, 'EHLO localhost', [250]);
    smtpCmd($fp, 'AUTH LOGIN', [334]);
    smtpCmd($fp, base64_encode($user), [334]);
    smtpCmd($fp, base64_encode($pass), [235]);

    smtpCmd($fp, 'MAIL FROM:<' . $from . '>', [250]);
    foreach ($toList as $to) {
        $to = trim((string)$to);
        if ($to !== '') smtpCmd($fp, 'RCPT TO:<' . $to . '>', [250, 251]);
    }

    smtpCmd($fp, 'DATA', [354]);

    $boundary = '=_Toner_' . md5((string)microtime(true));
    if ($textBody === '') $textBody = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $htmlBody));

    $headers = [];
    $headers[] = 'Date: ' . date('r');
    $headers[] = 'From: ' . encodeHeader($fromName) . ' <' . $from . '>';
    $headers[] = 'To: ' . implode(', ', $toList);
    $headers[] = 'Subject: ' . encodeHeader($subject);
    $headers[] = 'MIME-Version: 1.0';
    $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';

    $msg = implode("\r\n", $headers) . "\r\n\r\n";
    $msg .= '--' . $boundary . "\r\n";
    $msg .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $msg .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
    $msg .= $textBody . "\r\n\r\n";
    $msg .= '--' . $boundary . "\r\n";
    $msg .= "Content-Type: text/html; charset=UTF-8\r\n";
    $msg .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
    $msg .= $htmlBody . "\r\n\r\n";
    $msg .= '--' . $boundary . "--\r\n";

    // Dot stuffing según SMTP.
    $msg = preg_replace('/^\./m', '..', $msg);
    fwrite($fp, $msg . "\r\n.\r\n");
    $resp = smtpLeer($fp);
    $code = intval(substr($resp, 0, 3));
    if ($code !== 250) {
        fclose($fp);
        throw new Exception('SMTP error al enviar DATA: ' . trim($resp));
    }

    smtpCmd($fp, 'QUIT', [221]);
    fclose($fp);
    return true;
}


// =========================================================
// PRUEBA RÁPIDA SOLO CORREO
// No revisa impresoras. Sirve para comprobar SMTP Outlook/Microsoft 365 primero.
// URL: revisar_toner_bajo.php?solo_correo=1
// =========================================================
if ($solo_correo) {
    header('Content-Type: text/html; charset=UTF-8');
header('Connection: close');
    $asunto_prueba = 'Prueba alerta tóner - Soporte IT';
    $html_prueba = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body style="font-family:Arial,Helvetica,sans-serif;background:#f3f5f8;padding:24px;color:#111;">'
        . '<div style="max-width:720px;margin:auto;background:#fff;border-radius:14px;border-top:6px solid #ffc107;padding:22px;box-shadow:0 8px 24px rgba(0,0,0,.08);">'
        . '<h2 style="margin:0 0 10px 0;">Prueba de correo automático</h2>'
        . '<p style="font-size:14px;">Este es un correo de prueba enviado desde <b>revisar_toner_bajo.php</b>.</p>'
        . '<p style="font-size:13px;color:#555;">Si recibes este mensaje, el SMTP de Outlook/Microsoft 365 está funcionando.</p>'
        . '<p style="font-size:12px;color:#777;">Fecha: ' . h(fechaHoraChile('d-m-Y H:i:s')) . '</p>'
        . '</div></body></html>';

    echo '<div style="font-family:Arial;padding:24px">';
    echo '<h2>Prueba rápida de correo</h2>';
    echo '<p>Enviando desde <b>' . h($MAIL_FROM) . '</b> hacia <b>' . h(implode(', ', $MAIL_TO)) . '</b>...</p>';

    try {
        smtpEnviarCorreo($SMTP_HOST, $SMTP_PORT, $SMTP_USER, $SMTP_PASS, $MAIL_FROM, $MAIL_FROM_NAME, $MAIL_TO, $asunto_prueba, $html_prueba);
        echo '<div style="background:#e8f7ee;color:#147a35;border-left:5px solid #28a745;padding:12px;border-radius:10px;font-weight:900;">Correo de prueba enviado correctamente.</div>';
    } catch (Throwable $e) {
        echo '<div style="background:#fdecef;color:#b82130;border-left:5px solid #dc3545;padding:12px;border-radius:10px;font-weight:900;">Error al enviar: ' . h($e->getMessage()) . '</div>';
    }

    echo '<p style="margin-top:18px;"><a href="revisar_toner_bajo.php?probar=1&limite=3" style="background:#111;color:#ffc107;padding:10px 14px;border-radius:999px;text-decoration:none;font-weight:900;">Probar lectura con 3 impresoras</a></p>';
    echo '</div>';
    exit;
}

// =========================================================
// TABLA DE CONTROL DE ALERTAS
// =========================================================
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS toner_alertas_enviadas (
        id INT AUTO_INCREMENT PRIMARY KEY,
        hh VARCHAR(50) NOT NULL,
        ip VARCHAR(100) NULL,
        sucursal VARCHAR(150) NULL,
        toner_porcentaje INT NOT NULL,
        contador VARCHAR(100) NULL,
        fecha_envio DATE NOT NULL,
        creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_alerta_dia (hh, fecha_envio)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Throwable $e) {
    // Si falla, se muestra al final.
}

// =========================================================
// VISTA RÁPIDA DE DESTINATARIOS, SIN LEER IP NI ENVIAR CORREO
// =========================================================
if (!$es_cli && isset($_GET['destinatarios'])) {
    $filtroDest = trim((string)($_GET['sucursal'] ?? ''));
    $destinatarios_toner = cargarDestinatariosToner($pdo, $MAIL_TO);

    if ($filtroDest !== '') {
        $stmtPrev = $pdo->prepare("SELECT id, hh, sucursal, ubicacion_fisica, ip, tipo_uso, numero_serie
                                   FROM impresoras
                                   WHERE sucursal = ?
                                   ORDER BY sucursal ASC, ubicacion_fisica ASC, hh ASC");
        $stmtPrev->execute([$filtroDest]);
    } else {
        $stmtPrev = $pdo->query("SELECT id, hh, sucursal, ubicacion_fisica, ip, tipo_uso, numero_serie
                                 FROM impresoras
                                 ORDER BY sucursal ASC, ubicacion_fisica ASC, hh ASC");
    }

    $preview = [];
    foreach ($stmtPrev->fetchAll(PDO::FETCH_ASSOC) as $impPrev) {
        $credPrev = obtenerConfigSucursal($destinatarios_toner, $impPrev['sucursal'] ?? '');
        $destPrev = destinoAlertaToner([
            'sucursal' => $impPrev['sucursal'] ?? '',
            'ubicacion' => $impPrev['ubicacion_fisica'] ?? '',
            'hh' => $impPrev['hh'] ?? '',
            'ip' => $impPrev['ip'] ?? '',
            'tipo' => $impPrev['tipo_uso'] ?? '',
        ], $credPrev, $MAIL_TO);

        $preview[] = [
            'sucursal' => trim((string)($impPrev['sucursal'] ?? '')),
            'ubicacion' => trim((string)($impPrev['ubicacion_fisica'] ?? '')),
            'hh' => trim((string)($impPrev['hh'] ?? '')),
            'ip' => trim((string)($impPrev['ip'] ?? '')),
            'tipo' => trim((string)($impPrev['tipo_uso'] ?? '')),
            'destino' => $destPrev['detalle'] ?? '',
            'correos' => $destPrev['correos'] ?? [],
        ];
    }

    header('Content-Type: text/html; charset=UTF-8');
    ?>
    <!DOCTYPE html>
    <html lang="es">
    <head>
        <meta charset="UTF-8">
        <title>Vista previa destinatarios tóner</title>
        <style>
            body{font-family:Arial,Helvetica,sans-serif;background:#f3f5f8;margin:0;padding:24px;color:#111;}
            .box{max-width:1180px;margin:0 auto;background:#fff;border-radius:14px;border-top:6px solid #ffc107;padding:20px;box-shadow:0 8px 24px rgba(0,0,0,.08);}
            h1{margin:0 0 8px;font-size:24px;text-transform:uppercase;}
            p{margin:6px 0 16px;color:#555;font-weight:800;}
            table{width:100%;border-collapse:collapse;background:#fff;font-size:12px;}
            th{background:#111;color:#ffc107;text-transform:uppercase;padding:9px;border:1px solid #333;text-align:left;}
            td{padding:8px;border:1px solid #ddd;vertical-align:top;}
            .mail{display:block;font-weight:900;color:#111;margin-bottom:3px;}
            .warn{background:#fff8df;color:#5d4700;border-left:5px solid #ffc107;padding:12px;border-radius:10px;font-weight:900;margin-bottom:14px;}
            .actions a{display:inline-block;margin-right:8px;background:#111;color:#ffc107;text-decoration:none;padding:9px 13px;border-radius:999px;font-weight:900;font-size:12px;text-transform:uppercase;}
        </style>
    </head>
    <body>
        <div class="box">
            <h1>Vista previa de destinatarios de tóner</h1>
            <div class="warn">Esta vista no lee tóner, no consulta IPs y no envía correos. Solo muestra a quién se enviaría según sucursal y ubicación.</div>
            <p>Registros revisados: <b><?= count($preview) ?></b><?= $filtroDest !== '' ? ' · Filtro: <b>' . h($filtroDest) . '</b>' : '' ?></p>
            <div class="actions">
                <a href="revisar_toner_bajo.php?destinatarios=1">Ver todas</a>
                <a href="revisar_toner_bajo.php?destinatarios=1&sucursal=Casa%20Matriz">Casa Matriz</a>
                <a href="revisar_toner_bajo.php?destinatarios=1&sucursal=Valle%20Grande">Valle Grande</a>
            </div>
            <br>
            <table>
                <thead>
                    <tr>
                        <th>Sucursal</th>
                        <th>Ubicación</th>
                        <th>HH</th>
                        <th>IP</th>
                        <th>Destino</th>
                        <th>Correos</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($preview as $p): ?>
                        <tr>
                            <td><b><?= h($p['sucursal']) ?></b></td>
                            <td><?= h($p['ubicacion'] ?: 'Sin ubicación') ?></td>
                            <td><b><?= h($p['hh']) ?></b></td>
                            <td><?= h($p['ip']) ?></td>
                            <td><?= h($p['destino']) ?></td>
                            <td>
                                <?php foreach ($p['correos'] as $correoPrev): ?>
                                    <span class="mail"><?= h($correoPrev) ?></span>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </body>
    </html>
    <?php
    exit;
}

// =========================================================
// LEER IMPRESORAS
// =========================================================
// MODO PRUEBAS POR SUCURSAL:
// Para que no demore revisando las 57 impresoras, cuando se indica una sucursal
// solo se consultan las impresoras de esa sucursal. Así la prueba es más rápida
// y el correo contiene únicamente esa sucursal.
$sucursal_sql_filtro = $MODO_TODAS_SUCURSALES ? '' : trim((string)$SUCURSAL_PRUEBA_CORREO);

if ($sucursal_sql_filtro !== '') {
    $stmt = $pdo->prepare("SELECT id, hh, sucursal, ubicacion_fisica, ip, tipo_uso, numero_serie
                           FROM impresoras
                           WHERE ip IS NOT NULL
                             AND TRIM(ip) <> ''
                             AND sucursal = ?
                           ORDER BY sucursal ASC, hh ASC");
    $stmt->execute([$sucursal_sql_filtro]);
    $impresoras = $stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $stmt = $pdo->query("SELECT id, hh, sucursal, ubicacion_fisica, ip, tipo_uso, numero_serie
                         FROM impresoras
                         WHERE ip IS NOT NULL AND TRIM(ip) <> ''
                         ORDER BY sucursal ASC, hh ASC");
    $impresoras = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

if ($limite_prueba > 0) {
    $impresoras = array_slice($impresoras, 0, $limite_prueba);
}

$resultados = [];
$alertas = [];
$total_a_procesar = count($impresoras);

$fecha_hoy = fechaHoraChile('Y-m-d');

$cache_file = __DIR__ . '/toner_cache.json';
$cache_data = file_exists($cache_file) ? json_decode(file_get_contents($cache_file), true) : [];
if (!is_array($cache_data)) $cache_data = [];

foreach ($impresoras as $imp) {
    $id = (int)($imp['id'] ?? 0);
    $hh = trim((string)($imp['hh'] ?? ''));
    $ip = trim((string)($imp['ip'] ?? ''));
    $sucursal = trim((string)($imp['sucursal'] ?? ''));
    $ubicacion = trim((string)($imp['ubicacion_fisica'] ?? ''));
    $tipo = trim((string)($imp['tipo_uso'] ?? ''));
    $serie = trim((string)($imp['numero_serie'] ?? ''));

    $lectura = leerTonerContadorImpresora($ip, $hh);

    $row = [
        'id' => $id,
        'hh' => $hh,
        'ip' => $ip,
        'sucursal' => $sucursal,
        'ubicacion' => $ubicacion,
        'tipo' => $tipo,
        'serie' => $serie,
        'estado' => $lectura['estado'],
        'porcentaje' => $lectura['porcentaje'],
        'contador' => $lectura['contador'],
        'sistema' => $lectura['sistema'],
        'validacion' => $lectura['validacion']
    ];

    $resultados[] = $row;

    if ($GUARDAR_CACHE) {
        $cache_key = $ip . '|' . $hh;
        $cache_data[$cache_key] = [
            'estado' => $lectura['estado'],
            'sistema' => $lectura['sistema'],
            'time' => time()
        ];
    }

    if ($lectura['porcentaje'] !== null && (int)$lectura['porcentaje'] <= $UMBRAL_TONER) {
        $ya_enviado = false;

        if ($EVITAR_REPETIDOS_DIA && !$forzar_envio) {
            $stmtCheck = $pdo->prepare("SELECT COUNT(*) FROM toner_alertas_enviadas WHERE hh = ? AND fecha_envio = ?");
            $stmtCheck->execute([$hh, $fecha_hoy]);
            $ya_enviado = ((int)$stmtCheck->fetchColumn() > 0);
        }

        if (!$ya_enviado) {
            $alertas[] = $row;
        }
    }
}

if ($GUARDAR_CACHE) {
    @file_put_contents($cache_file, json_encode($cache_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

// =========================================================
// FILTRO TEMPORAL DE ENVÍO
// =========================================================
// Si se indica una sucursal, deja solo esa sucursal.
// Si se usa &todas=1, no filtra: agrupa y envía un correo por cada sucursal detectada.
if (!$MODO_TODAS_SUCURSALES && trim((string)$SUCURSAL_PRUEBA_CORREO) !== '') {
    $alertas = array_values(array_filter($alertas, function($a) use ($SUCURSAL_PRUEBA_CORREO) {
        return normalizarSucursalClave($a['sucursal'] ?? '') === normalizarSucursalClave($SUCURSAL_PRUEBA_CORREO);
    }));
}

// =========================================================
// ARMAR CORREO
// =========================================================
function construirHtmlCorreo(array $alertas, $umbral, array $credSucursal) {
    $fecha = fechaHoraChile('d-m-Y H:i');
    $total = count($alertas);
    $sucursal_titulo = $credSucursal['sucursal'] ?? ($alertas[0]['sucursal'] ?? 'Sucursal');
    $link_solicitud = trim((string)($credSucursal['link_solicitud'] ?? ''));
    if ($link_solicitud === '') $link_solicitud = 'https://soportedimacoficl.custhelp.com/app/sv/supplier/form';

    $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body style="font-family:Arial,Helvetica,sans-serif;background:#f3f5f8;margin:0;padding:24px;color:#111;">';
    $html .= '<div style="max-width:900px;margin:0 auto;background:#fff;border-radius:14px;border-top:6px solid #ffc107;box-shadow:0 8px 24px rgba(0,0,0,.08);overflow:hidden;">';
    $html .= '<div style="background:#111;color:#ffc107;padding:18px 22px;font-size:20px;font-weight:900;text-transform:uppercase;">Alerta de toner bajo - ' . h($sucursal_titulo) . '</div>';
    $html .= '<div style="padding:20px 22px;">';
    $html .= '<p style="margin:0 0 12px 0;font-size:14px;font-weight:700;color:#333;">Se detectaron <b>' . $total . '</b> impresora(s) listada(s) de <b>' . h($sucursal_titulo) . '</b> con tóner igual o menor a <b>' . intval($umbral) . '%</b>.</p>';
    $html .= '<p style="margin:0 0 18px 0;font-size:12px;color:#666;">Generado automáticamente el ' . h($fecha) . ' hrs.</p>';
    $html .= '<table style="width:100%;border-collapse:collapse;font-size:12px;">';
    $html .= '<thead><tr style="background:#111;color:#fff;text-transform:uppercase;">';
    foreach (['Sucursal', 'Ubicación', 'HH', 'Tipo', 'Tóner', 'Contador tiempo real'] as $th) {
        $html .= '<th style="padding:10px;border:1px solid #333;text-align:left;">' . h($th) . '</th>';
    }
    $html .= '</tr></thead><tbody>';

    foreach ($alertas as $a) {
        $pct = (int)($a['porcentaje'] ?? 0);
        $bg = $pct <= 29 ? '#dc3545' : '#ffc107';
        $fg = $pct <= 29 ? '#fff' : '#111';
        $html .= '<tr>';
        $html .= '<td style="padding:9px;border:1px solid #ddd;font-weight:800;">' . h($a['sucursal']) . '</td>';
        $html .= '<td style="padding:9px;border:1px solid #ddd;">' . h($a['ubicacion']) . '</td>';
        $html .= '<td style="padding:9px;border:1px solid #ddd;font-weight:800;">' . h($a['hh']) . '</td>';
        $html .= '<td style="padding:9px;border:1px solid #ddd;">' . h($a['tipo']) . '</td>';
        $html .= '<td style="padding:9px;border:1px solid #ddd;"><span style="display:inline-block;min-width:54px;text-align:center;background:' . $bg . ';color:' . $fg . ';border-radius:6px;padding:6px 8px;font-weight:900;">' . $pct . '%</span></td>';
        $html .= '<td style="padding:9px;border:1px solid #ddd;">' . h(limpiarNumero($a['contador'])) . '</td>';
        $html .= '</tr>';
    }

    $html .= '</tbody></table>';

    $html .= '<div style="margin-top:20px;border:1px solid #e6d27a;border-radius:12px;overflow:hidden;background:#fffdf0;">';
    $html .= '<div style="background:#ffc107;color:#111;padding:12px 14px;font-size:14px;font-weight:900;text-transform:uppercase;">Cómo solicitar el tóner</div>';
    $html .= '<div style="padding:14px 16px;font-size:12px;color:#222;line-height:1.45;">';
    $html .= '<p style="margin:0 0 10px 0;font-weight:800;">Realiza la solicitud solo para la(s) impresora(s) listada(s) arriba de la sucursal <b>' . h($sucursal_titulo) . '</b>.</p>';
    $html .= '<p style="margin:0 0 12px 0;"><a href="' . h($link_solicitud) . '" style="display:inline-block;background:#111;color:#ffc107;text-decoration:none;padding:10px 14px;border-radius:999px;font-weight:900;">Ingresar a solicitud Dimacofi</a></p>';
    $html .= '<table style="width:100%;border-collapse:collapse;margin:10px 0 12px 0;font-size:12px;">';
    $html .= '<tr><td style="padding:8px;border:1px solid #e1d69a;background:#fff7cf;font-weight:900;width:170px;">Correo de acceso</td><td style="padding:8px;border:1px solid #e1d69a;background:#fff;">' . h($credSucursal['correo_acceso'] ?? '') . '</td></tr>';
    $html .= '<tr><td style="padding:8px;border:1px solid #e1d69a;background:#fff7cf;font-weight:900;">Contraseña</td><td style="padding:8px;border:1px solid #e1d69a;background:#fff;">' . h($credSucursal['clave_acceso'] ?? '') . '</td></tr>';
    if (!empty($credSucursal['direccion_impresoras'])) {
        $html .= '<tr><td style="padding:8px;border:1px solid #e1d69a;background:#fff7cf;font-weight:900;">Dirección impresoras</td><td style="padding:8px;border:1px solid #e1d69a;background:#fff;">' . h($credSucursal['direccion_impresoras']) . '</td></tr>';
    }
    $html .= '</table>';
    $html .= '<ol style="margin:0;padding-left:18px;">';
    $html .= '<li style="margin-bottom:6px;"><b>Paso 1:</b> Inicia sesión con la cuenta de tu sucursal.</li>';
    $html .= '<li style="margin-bottom:6px;"><b>Paso 2:</b> Selecciona marca <b>RICOH</b>, busca el <b>HH</b> de la impresora y registra el contador.</li>';
    $html .= '<li style="margin-bottom:6px;"><b>Paso 3:</b> Completa los datos de despacho/contacto de la sucursal.</li>';
    $html .= '<li style="margin-bottom:6px;"><b>Paso 4:</b> En el selector de insumos deja cantidad <b>1</b> y presiona <b>Solicitar</b>.</li>';
    $html .= '</ol>';
    $html .= '<p style="margin:12px 0 0 0;color:#6b5a00;font-weight:800;">Importante: solicita tóner solo si realmente corresponde a tu sucursal y al HH informado.</p>';
    $html .= '</div></div>';

    $html .= '<div style="margin-top:16px;padding:12px;border-radius:10px;background:#fff8df;border:1px solid #ffe08a;font-size:12px;color:#5d4700;font-weight:700;">Este aviso solo considera impresoras que respondieron correctamente y cuyo HH coincide con el registro. Las impresoras Offline no se incluyen como tóner bajo.</div>';
    $html .= '</div></div></body></html>';
    return $html;
}

$correo_enviado = false;
$error_correo = '';
$asunto = 'Alerta de toner bajo - impresoras <= ' . $UMBRAL_TONER . '%';
$html_correo = '';
$envios_sucursal = [];
$errores_sucursal = [];
$alertas_por_sucursal = [];
$destinatarios_toner = cargarDestinatariosToner($pdo, $MAIL_TO);

foreach ($alertas as $a) {
    $nombreSucursal = $a['sucursal'] ?? '';
    $cred = obtenerConfigSucursal($destinatarios_toner, $nombreSucursal);
    $destino = destinoAlertaToner($a, $cred, $MAIL_TO);
    $keyDestino = $destino['key'] ?: normalizarSucursalClave($nombreSucursal);
    if ($keyDestino === '') $keyDestino = 'sin-destino';

    if (!isset($alertas_por_sucursal[$keyDestino])) {
        $alertas_por_sucursal[$keyDestino] = [
            'alertas' => [],
            'cred' => $cred,
            'destino' => $destino,
        ];
    }

    $alertas_por_sucursal[$keyDestino]['alertas'][] = $a;
}

if (count($alertas_por_sucursal) > 0 && $debe_enviar_correo) {
    foreach ($alertas_por_sucursal as $keySuc => $grupoData) {
        $grupoAlertas = $grupoData['alertas'] ?? [];
        $cred = $grupoData['cred'] ?? [];
        $destino = $grupoData['destino'] ?? [];
        $nombreSucursalGrupo = $destino['sucursal'] ?? ($grupoAlertas[0]['sucursal'] ?? $keySuc);
        $detalleDestino = $destino['detalle'] ?? $nombreSucursalGrupo;
        $toList = $destino['correos'] ?? [];
        if (empty($toList)) $toList = $MAIL_TO;

        // En modo pruebas, aunque la tabla tenga otros correos, se envía solo a soporte.
        if (!empty($ENVIAR_SOLO_A_SOPORTE)) {
            $toList = $MAIL_TO;
        }

        // Prueba dirigida: todo el correo va solo a la dirección indicada.
        if ($correo_prueba !== '') {
            $toList = [$correo_prueba];
        }

        $asuntoSucursal = 'Alerta de toner bajo - ' . $detalleDestino . ' - impresoras <= ' . $UMBRAL_TONER . '%';
        if (!empty($cred)) {
            $cred['sucursal'] = $detalleDestino;
        }
        $htmlSucursal = construirHtmlCorreo($grupoAlertas, $UMBRAL_TONER, $cred);

        try {
            smtpEnviarCorreo($SMTP_HOST, $SMTP_PORT, $SMTP_USER, $SMTP_PASS, $MAIL_FROM, $MAIL_FROM_NAME, $toList, $asuntoSucursal, $htmlSucursal);
            $correo_enviado = true;
            $envios_sucursal[] = [
                'sucursal' => $detalleDestino,
                'correos' => $toList,
                'cantidad' => count($grupoAlertas)
            ];

            foreach ($grupoAlertas as $a) {
                if ($correo_prueba !== '') continue; // prueba: no marcar como alerta enviada
                try {
                    $stmtIns = $pdo->prepare("INSERT IGNORE INTO toner_alertas_enviadas (hh, ip, sucursal, toner_porcentaje, contador, fecha_envio) VALUES (?, ?, ?, ?, ?, ?)");
                    $stmtIns->execute([
                        $a['hh'],
                        $a['ip'],
                        $a['sucursal'],
                        (int)$a['porcentaje'],
                        (string)$a['contador'],
                        $fecha_hoy
                    ]);
                } catch (Throwable $e) {}
            }
        } catch (Throwable $e) {
            $errores_sucursal[] = [
                'sucursal' => $detalleDestino,
                'error' => $e->getMessage()
            ];
            $error_correo = $e->getMessage();
        }
    }
}

// Vista previa en navegador: deja un correo de ejemplo para la primera sucursal detectada.
if (count($alertas_por_sucursal) > 0) {
    $primerGrupo = reset($alertas_por_sucursal);
    $alertasVista = $primerGrupo['alertas'] ?? [];
    $credVista = $primerGrupo['cred'] ?? [];
    if (!empty($primerGrupo['destino']['detalle'])) {
        $credVista['sucursal'] = $primerGrupo['destino']['detalle'];
    }
    $html_correo = construirHtmlCorreo($alertasVista, $UMBRAL_TONER, $credVista);
}

// =========================================================
// SALIDA PARA NAVEGADOR O CONSOLA
// =========================================================
if ($es_cli) {
    echo "Revision toner bajo " . date('Y-m-d H:i:s') . PHP_EOL;
    echo "Impresoras revisadas: " . count($resultados) . PHP_EOL;
    echo "Alertas nuevas: " . count($alertas) . PHP_EOL;
    echo "Correo enviado: " . ($correo_enviado ? 'SI' : 'NO') . PHP_EOL;
    echo "Envios por sucursal: " . count($envios_sucursal) . PHP_EOL;
    if ($error_correo !== '') echo "Error correo: " . $error_correo . PHP_EOL;
    exit;
}

// =========================================================
// MENSAJE VISUAL FINAL PARA NAVEGADOR
// =========================================================
$estado_visual_tipo = 'warn';
$estado_visual_titulo = 'Revisión finalizada.';
$estado_visual_detalles = [];

if ($debe_enviar_correo) {
    if (!empty($envios_sucursal)) {
        $estado_visual_tipo = 'ok';
        $estado_visual_titulo = '✅ Correo enviado correctamente.';
        foreach ($envios_sucursal as $env) {
            $estado_visual_detalles[] = 'Sucursal: ' . ($env['sucursal'] ?? '') . ' · ' . intval($env['cantidad'] ?? 0) . ' impresora(s) enviada(s) a ' . implode(', ', $env['correos'] ?? []);
        }
    } elseif (!empty($errores_sucursal)) {
        $estado_visual_tipo = 'bad';
        $estado_visual_titulo = '❌ No se pudo enviar el correo.';
        foreach ($errores_sucursal as $err) {
            $estado_visual_detalles[] = ($err['sucursal'] ?? '') . ': ' . ($err['error'] ?? 'Error desconocido');
        }
    } else {
        $estado_visual_tipo = 'warn';
        if (count($alertas) === 0) {
            $estado_visual_titulo = 'ℹ️ No se envió correo.';
            $estado_visual_detalles[] = ($MODO_TODAS_SUCURSALES ? 'No hay impresoras con tóner bajo para enviar en este momento.' : 'No hay impresoras de ' . $SUCURSAL_PRUEBA_CORREO . ' con tóner bajo para enviar en este momento.');
            $estado_visual_detalles[] = 'Para una prueba real evita refrescar varias veces la misma URL. El sistema bloquea duplicados para no mandar correos repetidos.';
        } else {
            $estado_visual_titulo = '⚠️ No se realizó envío.';
            $estado_visual_detalles[] = 'Se detectaron alertas, pero ninguna quedó lista para envío. Revisa el filtro de sucursal o la tabla de alertas enviadas.';
        }
    }
} else {
    $estado_visual_tipo = 'warn';
    $estado_visual_titulo = '🔎 Revisión ejecutada sin envío de correo.';
    $estado_visual_detalles[] = 'Para enviar correo usa el botón “Probar y enviar correo”.';
}

header('Content-Type: text/html; charset=UTF-8');
header('Connection: close');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Revisión automática de tóner</title>
    <style>
        body{font-family:Arial,Helvetica,sans-serif;background:#f3f5f8;margin:0;padding:24px;color:#111;}
        .box{max-width:1180px;margin:0 auto 18px;background:#fff;border-radius:14px;border-top:6px solid #111;padding:20px;box-shadow:0 8px 24px rgba(0,0,0,.08);}
        h1{margin:0 0 6px;font-size:24px;text-transform:uppercase;}
        p{margin:6px 0;color:#555;font-weight:700;}
        .ok{background:#e8f7ee;color:#147a35;border-left:5px solid #28a745;padding:12px;border-radius:10px;font-weight:900;}
        .bad{background:#fdecef;color:#b82130;border-left:5px solid #dc3545;padding:12px;border-radius:10px;font-weight:900;}
        .warn{background:#fff8df;color:#5d4700;border-left:5px solid #ffc107;padding:12px;border-radius:10px;font-weight:900;}
        table{width:100%;border-collapse:collapse;background:#fff;font-size:12px;}
        th{background:#111;color:#ffc107;text-transform:uppercase;padding:9px;border:1px solid #333;text-align:left;}
        td{padding:8px;border:1px solid #ddd;}
        .pct{display:inline-block;min-width:52px;text-align:center;border-radius:6px;padding:5px 8px;font-weight:900;}
        .red{background:#dc3545;color:#fff}.yellow{background:#ffc107;color:#111}.gray{background:#6c757d;color:#fff}.green{background:#28a745;color:#fff}
        .actions a{display:inline-block;margin-right:8px;background:#111;color:#ffc107;text-decoration:none;padding:10px 14px;border-radius:999px;font-weight:900;font-size:12px;text-transform:uppercase;}
        .top-status{max-width:1180px;margin:0 auto 18px;border-radius:14px;padding:16px 20px;box-shadow:0 8px 24px rgba(0,0,0,.08);font-weight:900;}
        .top-status.ok{background:#e8f7ee;color:#147a35;border-left:6px solid #28a745;}
        .top-status.bad{background:#fdecef;color:#b82130;border-left:6px solid #dc3545;}
        .top-status.warn{background:#fff8df;color:#5d4700;border-left:6px solid #ffc107;}
        .mini{display:block;margin-top:6px;font-size:12px;font-weight:700;color:inherit;opacity:.9;}
    </style>
</head>
<body>
    <div class="top-status <?= h($estado_visual_tipo) ?>">
        <?= h($estado_visual_titulo) ?>
        <?php foreach ($estado_visual_detalles as $detalle): ?>
            <span class="mini"><?= h($detalle) ?>.</span>
        <?php endforeach; ?>
    </div>

    <div class="box">
        <h1>Revisión automática de tóner</h1>
        <p>Impresoras revisadas: <b><?= count($resultados) ?></b></p>
        <p>Alertas nuevas bajo <?= intval($UMBRAL_TONER) ?>%: <b><?= count($alertas) ?></b></p>
        <?php if ($MODO_TODAS_SUCURSALES): ?>
            <p>Filtro: <b>Todas las sucursales</b></p>
            <p>Procesamiento: se revisaron <b><?= intval($total_a_procesar) ?></b> impresora(s) registradas. Se enviará un correo separado por cada sucursal con alerta.</p>
        <?php else: ?>
            <p>Filtro: <b><?= h($SUCURSAL_PRUEBA_CORREO) ?></b></p>
            <p>Procesamiento: se revisaron <b><?= intval($total_a_procesar) ?></b> impresora(s) de esta sucursal.</p>
        <?php endif; ?>
        <p>Modo: <?= $modo_prueba ? 'Prueba navegador' : 'Navegador' ?> · Fecha: <?= h(fechaHoraChile('d-m-Y H:i:s')) ?></p>
        <?php if ($correo_prueba !== ''): ?>
            <p style="background:#fff7cf;border-left:4px solid #f0b800;padding:8px 10px;font-weight:900;">PRUEBA: el correo se envía solo a <b><?= h($correo_prueba) ?></b>. No llega a la sucursal y no se registra como alerta enviada.</p>
        <?php endif; ?>
        <p>Estado de envío: <b><?= h($estado_visual_titulo) ?></b></p>
        <?php if (!empty($envios_sucursal)): ?>
            <p>Último envío: <b><?= intval($envios_sucursal[0]['cantidad'] ?? 0) ?></b> impresora(s) enviada(s) a <b><?= h(implode(', ', $envios_sucursal[0]['correos'] ?? [])) ?></b></p>
        <?php endif; ?>
        <div class="actions">
            <?php if ($MODO_TODAS_SUCURSALES): ?>
                <a href="revisar_toner_bajo.php?probar=1&todas=1">Solo probar todas</a>
                <a href="revisar_toner_bajo.php?probar=1&enviar=1&todas=1">Enviar todas por sucursal</a>
            <?php else: ?>
                <a href="revisar_toner_bajo.php?probar=1&sucursal=<?= urlencode($SUCURSAL_PRUEBA_CORREO) ?>">Solo probar</a>
                <a href="revisar_toner_bajo.php?probar=1&enviar=1&sucursal=<?= urlencode($SUCURSAL_PRUEBA_CORREO) ?>">Probar y enviar correo</a>
                <a href="revisar_toner_bajo.php?probar=1&enviar=1&todas=1">Enviar todas por sucursal</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($debe_enviar_correo): ?>
        <div class="box">
            <?php if (!empty($envios_sucursal)): ?>
                <div class="ok">Correo(s) enviados correctamente por sucursal.</div>
                <ul>
                    <?php foreach ($envios_sucursal as $env): ?>
                        <li><b><?= h($env['sucursal']) ?></b>: <?= intval($env['cantidad']) ?> impresora(s) enviadas a <?= h(implode(', ', $env['correos'])) ?>.</li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if (!empty($errores_sucursal)): ?>
                <?php foreach ($errores_sucursal as $err): ?>
                    <div class="bad">No se pudo enviar <?= h($err['sucursal']) ?>: <?= h($err['error']) ?></div>
                <?php endforeach; ?>
            <?php elseif (count($alertas) === 0): ?>
                <div class="warn">No hay alertas nuevas para enviar hoy.</div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="box">
        <h2>Alertas detectadas</h2>
        <?php if (count($alertas) === 0): ?>
            <div class="ok">No se detectaron impresoras nuevas con tóner bajo el umbral.</div>
        <?php else: ?>
            <table>
                <thead><tr><th>Sucursal</th><th>Ubicación</th><th>HH</th><th>IP</th><th>Tipo</th><th>Tóner</th><th>Contador tiempo real</th></tr></thead>
                <tbody>
                <?php foreach ($alertas as $a): $pct = (int)$a['porcentaje']; ?>
                    <tr>
                        <td><?= h($a['sucursal']) ?></td>
                        <td><?= h($a['ubicacion']) ?></td>
                        <td><b><?= h($a['hh']) ?></b></td>
                        <td><?= h($a['ip']) ?></td>
                        <td><?= h($a['tipo']) ?></td>
                        <td><span class="pct <?= $pct <= 29 ? 'red' : 'yellow' ?>"><?= $pct ?>%</span></td>
                        <td><?= h(limpiarNumero($a['contador'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <div class="box">
        <h2>Resultado completo</h2>
        <table>
            <thead><tr><th>Sucursal</th><th>Ubicación</th><th>HH</th><th>IP</th><th>Estado</th><th>Contador tiempo real</th><th>Validación</th></tr></thead>
            <tbody>
            <?php foreach ($resultados as $r):
                $pct = $r['porcentaje'];
                $class = 'gray';
                $estado = $r['estado'];
                if ($pct !== null) $class = ((int)$pct <= 29) ? 'red' : (((int)$pct <= 50) ? 'yellow' : 'green');
            ?>
                <tr>
                    <td><?= h($r['sucursal']) ?></td>
                    <td><?= h($r['ubicacion']) ?></td>
                    <td><b><?= h($r['hh']) ?></b></td>
                    <td><?= h($r['ip']) ?></td>
                    <td><span class="pct <?= $class ?>"><?= h($estado) ?></span></td>
                    <td><?= h(limpiarNumero($r['contador'])) ?></td>
                    <td><?= h($r['validacion']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="box">
        <div class="ok">Proceso finalizado. Si Chrome queda con el icono cargando, puedes actualizar o cerrar esta pestaña; la revisión ya terminó.</div>
    </div>

    <script>
        // MODO PRUEBAS: no se limpia la URL para permitir reenviar manualmente.
    </script>
</body>
</html>
<?php
if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); }
exit;
?>
