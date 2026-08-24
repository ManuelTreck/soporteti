<?php
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);
set_time_limit(0);
date_default_timezone_set('America/Santiago');

/*
    revisar_licencias_vencimiento.php
    Revisa contratos/licencias próximos a vencer y envía UN correo consolidado
    para Soporte TI. Incluye Microsoft, Internet, Firewall, impresoras y otros
    contratos que estén registrados en contratos_ti con fecha_termino.

    Guardar en:
    C:\xampp\htdocs\soporte\revisar_licencias_vencimiento.php

    Prueba navegador sin enviar:
    http://localhost/soporte/revisar_licencias_vencimiento.php?probar=1

    Prueba enviando correo:
    http://localhost/soporte/revisar_licencias_vencimiento.php?probar=1&enviar=1

    Forzar reenvío de prueba:
    http://localhost/soporte/revisar_licencias_vencimiento.php?probar=1&enviar=1&forzar=1

    Solo Microsoft, si alguna vez quieres filtrar:
    http://localhost/soporte/revisar_licencias_vencimiento.php?probar=1&microsoft=1

    Automático Windows:
    C:\xampp\php\php.exe C:\xampp\htdocs\soporte\revisar_licencias_vencimiento.php
*/

require __DIR__ . '/conexion.php';

if (file_exists(__DIR__ . '/config_correo.php')) {
    require_once __DIR__ . '/config_correo.php';
}

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function fechaHoraChile($formato = 'd-m-Y H:i') {
    return (new DateTime('now', new DateTimeZone('America/Santiago')))->format($formato);
}

function fechaValidaLicencia($fecha) {
    $fecha = trim((string)($fecha ?? ''));
    if ($fecha === '' || $fecha === '0000-00-00' || strtoupper($fecha) === 'NULL' || strtoupper($fecha) === 'N/A') return false;
    return strtotime($fecha) !== false;
}

function fechaCLLicencia($fecha) {
    if (!fechaValidaLicencia($fecha)) return 'Sin fecha';
    return date('d-m-Y', strtotime($fecha));
}

function diasRestantesLicencia($fechaTermino) {
    if (!fechaValidaLicencia($fechaTermino)) return null;
    $hoy = new DateTime(date('Y-m-d'), new DateTimeZone('America/Santiago'));
    $fin = new DateTime(date('Y-m-d', strtotime($fechaTermino)), new DateTimeZone('America/Santiago'));
    return (int)$hoy->diff($fin)->format('%r%a');
}

function estadoVencimientoLicencia($dias) {
    if ($dias === null) return 'Sin fecha';
    if ($dias < 0) return 'Vencida';
    if ($dias === 0) return 'Vence hoy';
    if ($dias <= 7) return 'Crítica';
    if ($dias <= 30) return 'Por vencer';
    return 'Aviso preventivo';
}

function umbralAlertaLicencia($dias, array $umbrales) {
    if ($dias === null) return null;
    if ($dias < 0) return -1;
    sort($umbrales, SORT_NUMERIC);
    foreach ($umbrales as $u) {
        if ($dias <= $u) return (int)$u;
    }
    return null;
}

function encodeHeaderLicencia($text) {
    return '=?UTF-8?B?' . base64_encode((string)$text) . '?=';
}

function smtpLeerLicencia($fp) {
    $data = '';
    while ($line = fgets($fp, 515)) {
        $data .= $line;
        if (strlen($line) >= 4 && $line[3] === ' ') break;
    }
    return $data;
}

function smtpCmdLicencia($fp, $cmd, array $codigos_ok) {
    fwrite($fp, $cmd . "\r\n");
    $resp = smtpLeerLicencia($fp);
    $code = intval(substr($resp, 0, 3));
    if (!in_array($code, $codigos_ok, true)) {
        throw new Exception('SMTP error con comando [' . $cmd . ']: ' . trim($resp));
    }
    return $resp;
}

function listaCorreosLicencia($valor) {
    if (is_array($valor)) {
        $parts = $valor;
    } else {
        $parts = preg_split('/[;,]+/', (string)$valor);
    }

    $out = [];
    foreach ($parts as $p) {
        $p = trim((string)$p);
        if ($p !== '' && filter_var($p, FILTER_VALIDATE_EMAIL)) {
            $out[] = $p;
        }
    }
    return array_values(array_unique($out));
}

function smtpEnviarCorreoLicencia($host, $port, $user, $pass, $from, $fromName, array $toList, $subject, $htmlBody, $textBody = '') {
    $host = trim((string)$host);
    $port = (int)$port;
    $user = trim((string)$user);
    $pass = (string)$pass;
    $from = trim((string)$from);
    $fromName = trim((string)$fromName);

    if ($host === '' || $port <= 0 || $user === '' || $pass === '' || $from === '') {
        throw new Exception('Falta configurar SMTP en config_correo.php.');
    }

    $toList = listaCorreosLicencia($toList);
    if (empty($toList)) {
        throw new Exception('No hay destinatarios válidos para enviar la alerta.');
    }

    $fp = fsockopen($host, $port, $errno, $errstr, 30);
    if (!$fp) throw new Exception("No se pudo conectar a SMTP: $errstr ($errno)");

    stream_set_timeout($fp, 30);
    $banner = smtpLeerLicencia($fp);
    if (intval(substr($banner, 0, 3)) !== 220) {
        fclose($fp);
        throw new Exception('SMTP no respondió 220: ' . trim($banner));
    }

    $ehlo = defined('SMTP_EHLO') ? SMTP_EHLO : 'localhost';
    smtpCmdLicencia($fp, 'EHLO ' . $ehlo, [250]);
    smtpCmdLicencia($fp, 'STARTTLS', [220]);

    if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
        fclose($fp);
        throw new Exception('No se pudo iniciar TLS con SMTP.');
    }

    smtpCmdLicencia($fp, 'EHLO ' . $ehlo, [250]);
    smtpCmdLicencia($fp, 'AUTH LOGIN', [334]);
    smtpCmdLicencia($fp, base64_encode($user), [334]);
    smtpCmdLicencia($fp, base64_encode($pass), [235]);

    smtpCmdLicencia($fp, 'MAIL FROM:<' . $from . '>', [250]);
    foreach ($toList as $to) {
        smtpCmdLicencia($fp, 'RCPT TO:<' . $to . '>', [250, 251]);
    }

    smtpCmdLicencia($fp, 'DATA', [354]);

    $boundary = '=_Contratos_' . md5((string)microtime(true));
    if ($textBody === '') {
        $textBody = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $htmlBody));
    }

    $headers = [];
    $headers[] = 'Date: ' . date('r');
    $headers[] = 'From: ' . encodeHeaderLicencia($fromName) . ' <' . $from . '>';
    $headers[] = 'To: ' . implode(', ', $toList);
    $headers[] = 'Subject: ' . encodeHeaderLicencia($subject);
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

    $msg = preg_replace('/^\./m', '..', $msg);
    fwrite($fp, $msg . "\r\n.\r\n");
    $resp = smtpLeerLicencia($fp);
    if (intval(substr($resp, 0, 3)) !== 250) {
        fclose($fp);
        throw new Exception('SMTP error al enviar DATA: ' . trim($resp));
    }

    smtpCmdLicencia($fp, 'QUIT', [221]);
    fclose($fp);
    return true;
}

function tituloCategoriaContrato($categoria) {
    $cat = trim((string)($categoria ?? ''));
    $norm = mb_strtolower($cat, 'UTF-8');

    if (strpos($norm, 'microsoft') !== false || strpos($norm, 'licencia') !== false || strpos($norm, 'office') !== false) {
        return 'Microsoft 365 / Licencias';
    }
    if (strpos($norm, 'impresora') !== false || strpos($norm, 'dimacofi') !== false) {
        return 'Contratos de impresoras';
    }
    if (strpos($norm, 'firewall') !== false) {
        return 'Firewall';
    }
    if (strpos($norm, 'internet') !== false || strpos($norm, 'enlace') !== false) {
        return 'Internet / Enlaces';
    }
    if ($cat !== '') return $cat;
    return 'Otros contratos';
}

function ordenarCategoriasContrato($a, $b) {
    $orden = [
        'Microsoft 365 / Licencias' => 1,
        'Contratos de impresoras' => 2,
        'Firewall' => 3,
        'Internet / Enlaces' => 4,
        'Otros contratos' => 99,
    ];
    return ($orden[$a] ?? 50) <=> ($orden[$b] ?? 50) ?: strcmp($a, $b);
}

function valorTablaContrato($valor) {
    $valor = trim((string)($valor ?? ''));
    return $valor !== '' ? $valor : 'N/A';
}

function construirHtmlCorreoContratos(array $contratos, $umbralMax, array $toList) {
    $fecha = fechaHoraChile('d-m-Y H:i');
    $total = count($contratos);

    $grupos = [];
    foreach ($contratos as $c) {
        $titulo = tituloCategoriaContrato($c['categoria'] ?? '');
        if (!isset($grupos[$titulo])) $grupos[$titulo] = [];
        $grupos[$titulo][] = $c;
    }
    uksort($grupos, 'ordenarCategoriasContrato');

    $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body style="font-family:Arial,Helvetica,sans-serif;background:#f3f5f8;margin:0;padding:24px;color:#111;">';
    $html .= '<div style="max-width:980px;margin:0 auto;background:#fff;border-radius:14px;border-top:6px solid #ffc107;box-shadow:0 8px 24px rgba(0,0,0,.08);overflow:hidden;">';
    $html .= '<div style="background:#111;color:#ffc107;padding:18px 22px;font-size:20px;font-weight:900;text-transform:uppercase;">Alerta de contratos y licencias por vencer</div>';
    $html .= '<div style="padding:20px 22px;">';
    $html .= '<p style="margin:0 0 12px 0;font-size:14px;font-weight:700;color:#333;">Se detectaron <b>' . intval($total) . '</b> registro(s) con vencimiento dentro de los próximos <b>' . intval($umbralMax) . ' días</b>.</p>';
    $html .= '<p style="margin:0 0 8px 0;font-size:12px;color:#666;">Generado automáticamente el ' . h($fecha) . ' hrs.</p>';
    $html .= '<p style="margin:0 0 18px 0;font-size:12px;color:#666;">Destinatarios: ' . h(implode(', ', $toList)) . '</p>';

    foreach ($grupos as $tituloGrupo => $items) {
        $html .= '<div style="margin:18px 0 8px 0;background:#8a5d00;color:#fff;padding:10px 12px;border-radius:10px 10px 0 0;font-size:13px;font-weight:900;text-transform:uppercase;">' . h($tituloGrupo) . ' (' . count($items) . ')</div>';
        $html .= '<table style="width:100%;border-collapse:collapse;font-size:12px;margin:0 0 14px 0;">';
        $esGrupoImpresoras = ($tituloGrupo === 'Contratos de impresoras');
        $html .= '<thead><tr style="background:#111;color:#fff;text-transform:uppercase;">';
        $headers = $esGrupoImpresoras
            ? ['Servicio / contrato', 'Proveedor', 'Equipos cubiertos', 'En uso', 'Vence', 'Días restantes']
            : ['Servicio / contrato', 'Proveedor', 'Compradas/Total', 'En uso', 'Disponible', 'Vence', 'Días restantes', 'Estado'];
        foreach ($headers as $th) {
            $html .= '<th style="padding:10px;border:1px solid #333;text-align:left;">' . h($th) . '</th>';
        }
        $html .= '</tr></thead><tbody>';

        foreach ($items as $c) {
            $dias = (int)$c['dias_restantes'];
            $estado = estadoVencimientoLicencia($dias);
            $bg = '#17a2b8';
            $fg = '#fff';
            if ($dias < 0) { $bg = '#dc3545'; $fg = '#fff'; }
            elseif ($dias <= 7) { $bg = '#dc3545'; $fg = '#fff'; }
            elseif ($dias <= 30) { $bg = '#ffc107'; $fg = '#111'; }

            $nombre = trim((string)($c['tipo_item'] ?? ''));
            if ($nombre === '') $nombre = trim((string)($c['nombre'] ?? 'Sin nombre'));
            $detalle = trim((string)($c['plan_servicio'] ?? ''));
            if ($detalle === '') $detalle = trim((string)($c['sucursal'] ?? ''));

            $html .= '<tr>';
            $html .= '<td style="padding:9px;border:1px solid #ddd;font-weight:800;">' . h($nombre) . ($detalle !== '' ? '<br><span style="font-size:11px;color:#666;font-weight:700;">' . h($detalle) . '</span>' : '') . '</td>';
            $html .= '<td style="padding:9px;border:1px solid #ddd;">' . h(valorTablaContrato($c['proveedor'] ?? '')) . '</td>';
            $html .= '<td style="padding:9px;border:1px solid #ddd;text-align:center;font-weight:900;">' . h(valorTablaContrato($c['cantidad_total'] ?? '')) . '</td>';
            $html .= '<td style="padding:9px;border:1px solid #ddd;text-align:center;font-weight:900;">' . h(valorTablaContrato($c['cantidad_en_uso'] ?? '')) . '</td>';
            if (!$esGrupoImpresoras) {
                $html .= '<td style="padding:9px;border:1px solid #ddd;text-align:center;font-weight:900;">' . h(valorTablaContrato($c['cantidad_disponible'] ?? '')) . '</td>';
            }
            $html .= '<td style="padding:9px;border:1px solid #ddd;font-weight:900;">' . h(fechaCLLicencia($c['fecha_termino'] ?? '')) . '</td>';
            $html .= '<td style="padding:9px;border:1px solid #ddd;"><span style="display:inline-block;min-width:68px;text-align:center;background:' . $bg . ';color:' . $fg . ';border-radius:6px;padding:6px 8px;font-weight:900;">' . intval($dias) . ' días</span></td>';
            if (!$esGrupoImpresoras) {
                $html .= '<td style="padding:9px;border:1px solid #ddd;font-weight:800;">' . h($estado) . '</td>';
            }
            $html .= '</tr>';
        }

        $html .= '</tbody></table>';
    }

    $html .= '<div style="margin-top:20px;border:1px solid #e6d27a;border-radius:12px;overflow:hidden;background:#fffdf0;">';
    $html .= '<div style="background:#ffc107;color:#111;padding:12px 14px;font-size:14px;font-weight:900;text-transform:uppercase;">Qué revisar</div>';
    $html .= '<div style="padding:14px 16px;font-size:12px;color:#222;line-height:1.45;">';
    $html .= '<ol style="margin:0;padding-left:18px;">';
    $html .= '<li style="margin-bottom:6px;">Validar si el contrato o licencia se debe renovar, reducir, renegociar o cancelar.</li>';
    $html .= '<li style="margin-bottom:6px;">Revisar cantidades compradas, en uso y disponibles antes de renovar.</li>';
    $html .= '<li style="margin-bottom:6px;">Confirmar con el proveedor o portal correspondiente la fecha real de renovación.</li>';
    $html .= '<li style="margin-bottom:6px;">Actualizar el registro en el sistema si hubo cambios, pagos, renovaciones o bajas.</li>';
    $html .= '</ol>';
    $html .= '</div></div>';
    $html .= '</div></div></body></html>';
    return $html;
}

function estadoBadgeClassLicencia($dias) {
    if ($dias < 0) return 'red';
    if ($dias <= 7) return 'red';
    if ($dias <= 30) return 'yellow';
    return 'blue';
}

// =========================================================
// CONFIGURACIÓN ALERTA
// =========================================================
$es_cli = (php_sapi_name() === 'cli');
$args = $es_cli ? ($argv ?? []) : [];

$modo_prueba = (!$es_cli && isset($_GET['probar'])) || ($es_cli && in_array('--probar', $args, true));
$enviar_desde_web = (!$es_cli && isset($_GET['enviar']));
$forzar_envio = (!$es_cli && isset($_GET['forzar'])) || ($es_cli && in_array('--forzar', $args, true));
$debe_enviar_correo = $es_cli || $enviar_desde_web;

// Por defecto revisa TODOS los contratos con fecha de término.
// Si quieres filtrar solo Microsoft: ?microsoft=1 o --microsoft
$solo_microsoft = (!$es_cli && isset($_GET['microsoft'])) || ($es_cli && in_array('--microsoft', $args, true));

$UMBRAL_MAX_DIAS = (!$es_cli && isset($_GET['dias']))
    ? max(1, (int)$_GET['dias'])
    : (defined('LICENCIAS_ALERTA_DIAS') ? max(1, (int)LICENCIAS_ALERTA_DIAS) : 90);

$UMBRALES_ALERTA = [90, 60, 30, 15, 7, 1, 0];

// Destinatarios configurables desde config_correo.php:
// define('LICENCIAS_ALERTA_TO', 'manuel.hidalgo@treck.cl, otro@treck.cl');
$MAIL_TO = defined('LICENCIAS_ALERTA_TO')
    ? listaCorreosLicencia(LICENCIAS_ALERTA_TO)
    : ['manuel.hidalgo@treck.cl'];
if (empty($MAIL_TO)) $MAIL_TO = ['manuel.hidalgo@treck.cl'];

$SMTP_HOST_LOCAL = defined('SMTP_HOST') ? SMTP_HOST : '';
$SMTP_PORT_LOCAL = defined('SMTP_PORT') ? SMTP_PORT : 587;
$SMTP_USER_LOCAL = defined('SMTP_USER') ? SMTP_USER : '';
$SMTP_PASS_LOCAL = defined('SMTP_PASS') ? SMTP_PASS : '';
$MAIL_FROM = defined('SMTP_FROM') ? SMTP_FROM : $SMTP_USER_LOCAL;
$MAIL_FROM_NAME = defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'Soporte TI - Alertas de contratos';

// =========================================================
// TABLA CONTROL DE ALERTAS
// =========================================================
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS contratos_alertas_enviadas (
        id INT AUTO_INCREMENT PRIMARY KEY,
        contrato_id INT NOT NULL,
        fecha_termino DATE NOT NULL,
        dias_umbral INT NOT NULL,
        dias_restantes INT NOT NULL,
        destinatarios TEXT NULL,
        fecha_envio DATE NOT NULL,
        creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_alerta_contrato_umbral (contrato_id, fecha_termino, dias_umbral)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
} catch (Throwable $e) {}

// =========================================================
// LEER CONTRATOS / LICENCIAS
// =========================================================
$fechaHoy = fechaHoraChile('Y-m-d');
$fechaLimite = (new DateTime('now', new DateTimeZone('America/Santiago')))->modify('+' . intval($UMBRAL_MAX_DIAS) . ' days')->format('Y-m-d');

$params = [$fechaHoy, $fechaLimite];
$whereCategoria = '';
if ($solo_microsoft) {
    $whereCategoria = " AND (categoria LIKE '%Microsoft%' OR categoria LIKE '%Licencia%' OR nombre LIKE '%Microsoft%' OR fuente_importacion = 'microsoft_365_csv') ";
}

$sql = "SELECT * FROM contratos_ti
        WHERE fecha_termino IS NOT NULL
          AND fecha_termino <> '0000-00-00'
          AND fecha_termino BETWEEN ? AND ?
          AND (estado IS NULL OR estado NOT IN ('Finalizado','Cancelado','Rechazado'))
          $whereCategoria
        ORDER BY fecha_termino ASC, orden_importacion ASC, categoria ASC, nombre ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$contratos = $stmt->fetchAll(PDO::FETCH_ASSOC);

$contratosDetectados = [];
foreach ($contratos as $c) {
    $dias = diasRestantesLicencia($c['fecha_termino'] ?? null);
    $umbral = umbralAlertaLicencia($dias, $UMBRALES_ALERTA);
    if ($umbral === null) continue;
    if ($dias > $UMBRAL_MAX_DIAS) continue;
    $c['dias_restantes'] = $dias;
    $c['dias_umbral'] = $umbral;
    $contratosDetectados[] = $c;
}

// TEMPORAL: filtro de duplicados desactivado.
// Mientras esta versión esté activa, enviará todos los contratos/licencias detectados
// dentro del rango configurado, aunque ya se hayan avisado antes.
$contratosParaEnviar = $contratosDetectados;

$correo_enviado = false;
$error_correo = '';
$asunto = 'Alerta contratos y licencias por vencer - próximos ' . intval($UMBRAL_MAX_DIAS) . ' días';
$html_correo = construirHtmlCorreoContratos($contratosParaEnviar, $UMBRAL_MAX_DIAS, $MAIL_TO);

if ($debe_enviar_correo && count($contratosParaEnviar) > 0) {
    try {
        smtpEnviarCorreoLicencia($SMTP_HOST_LOCAL, $SMTP_PORT_LOCAL, $SMTP_USER_LOCAL, $SMTP_PASS_LOCAL, $MAIL_FROM, $MAIL_FROM_NAME, $MAIL_TO, $asunto, $html_correo);
        $correo_enviado = true;

        // TEMPORAL: no registrar envío en contratos_alertas_enviadas.
        // Así, cuando volvamos a activar el control de duplicados, esta prueba no deja registros nuevos.
    } catch (Throwable $e) {
        $error_correo = $e->getMessage();
    }
}

if ($es_cli) {
    echo "Revision contratos/licencias " . fechaHoraChile('Y-m-d H:i:s') . PHP_EOL;
    echo "Modo: " . ($solo_microsoft ? 'Solo Microsoft' : 'Todos los contratos') . PHP_EOL;
    echo "Detectados: " . count($contratosDetectados) . PHP_EOL;
    echo "Alertas para enviar: " . count($contratosParaEnviar) . PHP_EOL;
    echo "Destinatarios: " . implode(', ', $MAIL_TO) . PHP_EOL;
    echo "Correo enviado: " . ($correo_enviado ? 'SI' : 'NO') . PHP_EOL;
    if ($error_correo !== '') echo "Error correo: " . $error_correo . PHP_EOL;
    exit;
}

$estado_visual_tipo = 'warn';
$estado_visual_titulo = 'Revisión ejecutada sin envío.';
$estado_visual_detalles = [];

if ($debe_enviar_correo) {
    if ($correo_enviado) {
        $estado_visual_tipo = 'ok';
        $estado_visual_titulo = '✅ Correo de alerta enviado correctamente.';
        $estado_visual_detalles[] = 'Se enviaron ' . count($contratosParaEnviar) . ' registro(s) a ' . implode(', ', $MAIL_TO);
    } elseif ($error_correo !== '') {
        $estado_visual_tipo = 'bad';
        $estado_visual_titulo = '❌ No se pudo enviar el correo.';
        $estado_visual_detalles[] = $error_correo;
    } else {
        $estado_visual_tipo = 'warn';
        $estado_visual_titulo = 'ℹ️ No se envió correo.';
        $estado_visual_detalles[] = count($contratosDetectados) === 0
            ? 'No hay contratos/licencias por vencer dentro del rango configurado.'
            : 'No hay registros para enviar dentro del rango configurado.';
    }
} else {
    $estado_visual_detalles[] = 'Para enviar correo usa ?probar=1&enviar=1';
}

header('Content-Type: text/html; charset=UTF-8');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Revisión de contratos por vencer</title>
    <style>
        body{font-family:Arial,Helvetica,sans-serif;background:#f3f5f8;margin:0;padding:24px;color:#111;}
        .box{max-width:1180px;margin:0 auto 18px;background:#fff;border-radius:14px;border-top:6px solid #111;padding:20px;box-shadow:0 8px 24px rgba(0,0,0,.08);}
        h1{margin:0 0 6px;font-size:24px;text-transform:uppercase;}
        p{margin:6px 0;color:#555;font-weight:700;}
        .top-status{max-width:1180px;margin:0 auto 18px;border-radius:14px;padding:16px 20px;box-shadow:0 8px 24px rgba(0,0,0,.08);font-weight:900;}
        .top-status.ok{background:#e8f7ee;color:#147a35;border-left:6px solid #28a745;}
        .top-status.bad{background:#fdecef;color:#b82130;border-left:6px solid #dc3545;}
        .top-status.warn{background:#fff8df;color:#5d4700;border-left:6px solid #ffc107;}
        .mini{display:block;margin-top:6px;font-size:12px;font-weight:700;color:inherit;opacity:.9;}
        table{width:100%;border-collapse:collapse;background:#fff;font-size:12px;}
        th{background:#111;color:#ffc107;text-transform:uppercase;padding:9px;border:1px solid #333;text-align:left;}
        td{padding:8px;border:1px solid #ddd;vertical-align:top;}
        .pct{display:inline-block;min-width:70px;text-align:center;border-radius:6px;padding:5px 8px;font-weight:900;}
        .red{background:#dc3545;color:#fff}.yellow{background:#ffc107;color:#111}.blue{background:#17a2b8;color:#fff}.gray{background:#6c757d;color:#fff}
        .actions a{display:inline-block;margin:8px 8px 0 0;background:#111;color:#ffc107;text-decoration:none;padding:10px 14px;border-radius:999px;font-weight:900;font-size:12px;text-transform:uppercase;}
        .actions a.yellow{background:#ffc107;color:#111;}
        .actions a.green{background:#dcfce7;color:#15803d;border:1px solid #86efac;}
        .section-title{background:#8a5d00;color:#fff;padding:10px 12px;border-radius:10px 10px 0 0;font-size:13px;font-weight:900;text-transform:uppercase;margin-top:16px;}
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
        <h1>Revisión de contratos y licencias por vencer</h1>
        <p>Rango revisado: <b><?= h($fechaHoy) ?></b> al <b><?= h($fechaLimite) ?></b>.</p>
        <p>Modo: <b><?= $solo_microsoft ? 'Solo Microsoft/licencias' : 'Todos los contratos con fecha' ?></b>.</p>
        <p>Destinatarios: <b><?= h(implode(', ', $MAIL_TO)) ?></b>.</p>
        <p style="color:#b45309;"><b>Control de duplicados:</b> desactivado temporalmente. Se enviará cada vez que se ejecute si hay registros dentro del rango.</p>
        <p>Registros detectados dentro de <?= intval($UMBRAL_MAX_DIAS) ?> días: <b><?= count($contratosDetectados) ?></b>.</p>
        <p>Alertas para enviar (duplicados desactivados temporalmente): <b><?= count($contratosParaEnviar) ?></b>.</p>
        <p>Fecha revisión: <b><?= h(fechaHoraChile('d-m-Y H:i:s')) ?></b>.</p>
        <div class="actions">
            <a href="revisar_licencias_vencimiento.php?probar=1">Solo probar todos</a>
            <a class="green" href="revisar_licencias_vencimiento.php?probar=1&enviar=1">Probar y enviar todos</a>
            <a class="yellow" href="revisar_licencias_vencimiento.php?probar=1&enviar=1&forzar=1">Forzar reenvío todos</a>
            <a href="revisar_licencias_vencimiento.php?probar=1&microsoft=1">Solo Microsoft</a>
            <a href="contratos.php">Volver a contratos</a>
        </div>
    </div>

    <div class="box">
        <h2>Registros detectados</h2>
        <?php if (count($contratosDetectados) === 0): ?>
            <div class="top-status ok">No hay contratos/licencias próximas a vencer dentro del rango.</div>
        <?php else: ?>
            <?php
            $gruposVista = [];
            foreach ($contratosDetectados as $c) {
                $titulo = tituloCategoriaContrato($c['categoria'] ?? '');
                if (!isset($gruposVista[$titulo])) $gruposVista[$titulo] = [];
                $gruposVista[$titulo][] = $c;
            }
            uksort($gruposVista, 'ordenarCategoriasContrato');
            ?>
            <?php foreach ($gruposVista as $tituloGrupo => $items): ?>
                <?php $esGrupoImpresorasVista = ($tituloGrupo === 'Contratos de impresoras'); ?>
                <div class="section-title"><?= h($tituloGrupo) ?> (<?= count($items) ?>)</div>
                <table>
                    <thead>
                        <tr>
                            <th>Servicio / contrato</th>
                            <th>Proveedor</th>
                            <th><?= $esGrupoImpresorasVista ? 'Equipos cubiertos' : 'Compradas/Total' ?></th>
                            <th>En uso</th>
                            <?php if (!$esGrupoImpresorasVista): ?>
                                <th>Disponible</th>
                            <?php endif; ?>
                            <th>Vence</th>
                            <th>Días restantes</th>
                            <?php if (!$esGrupoImpresorasVista): ?>
                                <th>Estado</th>
                            <?php endif; ?>
                            <th>Umbral</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $c):
                            $dias = (int)$c['dias_restantes'];
                            $class = estadoBadgeClassLicencia($dias);
                            $nombre = trim((string)($c['tipo_item'] ?? '')) ?: trim((string)($c['nombre'] ?? 'Sin nombre'));
                            $detalle = trim((string)($c['plan_servicio'] ?? '')) ?: trim((string)($c['sucursal'] ?? ''));
                        ?>
                        <tr>
                            <td><b><?= h($nombre) ?></b><?= $detalle !== '' ? '<br><small>' . h($detalle) . '</small>' : '' ?></td>
                            <td><?= h(valorTablaContrato($c['proveedor'] ?? '')) ?></td>
                            <td><?= h(valorTablaContrato($c['cantidad_total'] ?? '')) ?></td>
                            <td><?= h(valorTablaContrato($c['cantidad_en_uso'] ?? '')) ?></td>
                            <?php if (!$esGrupoImpresorasVista): ?>
                                <td><?= h(valorTablaContrato($c['cantidad_disponible'] ?? '')) ?></td>
                            <?php endif; ?>
                            <td><b><?= h(fechaCLLicencia($c['fecha_termino'] ?? '')) ?></b></td>
                            <td><span class="pct <?= h($class) ?>"><?= h($dias) ?> días</span></td>
                            <?php if (!$esGrupoImpresorasVista): ?>
                                <td><?= h(estadoVencimientoLicencia($dias)) ?></td>
                            <?php endif; ?>
                            <td><?= h($c['dias_umbral']) ?> días</td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <?php if (count($contratosParaEnviar) > 0): ?>
    <div class="box">
        <h2>Vista previa del correo</h2>
        <?= $html_correo ?>
    </div>
    <?php endif; ?>
</body>
</html>
