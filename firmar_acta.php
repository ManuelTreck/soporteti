<?php
require 'conexion.php';

date_default_timezone_set('America/Santiago');

try {
    // Chile continental en horario de invierno: UTC-04:00.
    // Corrige NOW(), CURRENT_TIMESTAMP y comparaciones de vencimiento del codigo.
    $pdo->exec("SET time_zone = '-04:00'");
} catch (Throwable $e) {
    // Si MySQL no permite cambiar la zona horaria, el sistema sigue funcionando.
}

// Opcional: crea config_correo.php en esta misma carpeta para envío real por correo SMTP.
// Debe definir: SMTP_HOST, SMTP_PORT, SMTP_USER, SMTP_PASS, SMTP_FROM, SMTP_FROM_NAME.
if (file_exists(__DIR__ . '/config_correo.php')) {
    require __DIR__ . '/config_correo.php';
}

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function asegurarTablaActasEntrega(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS actas_entrega (
            id INT AUTO_INCREMENT PRIMARY KEY,
            folio VARCHAR(80) NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            usuario_nombre VARCHAR(150) NOT NULL,
            usuario_correo VARCHAR(180) DEFAULT NULL,
            usuario_celular VARCHAR(50) DEFAULT NULL,
            sucursal VARCHAR(150) DEFAULT NULL,
            tipo_equipo VARCHAR(50) DEFAULT NULL,
            modelo VARCHAR(180) DEFAULT NULL,
            numero_serie VARCHAR(120) DEFAULT NULL,
            accesorios TEXT DEFAULT NULL,
            entregado_por VARCHAR(150) DEFAULT NULL,
            fecha_entrega DATE DEFAULT NULL,
            observaciones TEXT DEFAULT NULL,
            estado VARCHAR(30) NOT NULL DEFAULT 'pendiente',
            codigo_hash VARCHAR(255) DEFAULT NULL,
            codigo_expira DATETIME DEFAULT NULL,
            codigo_validacion VARCHAR(90) DEFAULT NULL,
            acepto_firma_en DATETIME DEFAULT NULL,
            firmado_en DATETIME DEFAULT NULL,
            ip_firma VARCHAR(80) DEFAULT NULL,
            navegador_firma TEXT DEFAULT NULL,
            hash_documento CHAR(64) DEFAULT NULL,
            creado_en DATETIME DEFAULT CURRENT_TIMESTAMP,
            actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_estado (estado),
            KEY idx_folio (folio),
            KEY idx_usuario (usuario_nombre)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Compatibilidad con MariaDB/XAMPP:
    // Intentamos agregar columnas nuevas y si ya existen no se detiene el sistema.
    $alteraciones = [
        "ALTER TABLE actas_entrega ADD COLUMN acepto_firma_en DATETIME DEFAULT NULL AFTER codigo_validacion"
    ];

    foreach ($alteraciones as $sqlAlter) {
        try {
            $pdo->exec($sqlAlter);
        } catch (PDOException $e) {
            $msg = strtolower($e->getMessage());
            if (strpos($msg, 'duplicate column') === false && strpos($msg, 'duplicado') === false && strpos($msg, 'ya existe') === false) {
                throw $e;
            }
        }
    }
}

function fechaMostrar($fecha): string {
    $fecha = trim((string)$fecha);
    if ($fecha === '' || $fecha === '0000-00-00') return date('d-m-Y');
    $ts = strtotime($fecha);
    return $ts ? date('d-m-Y', $ts) : $fecha;
}

function codigoValidacionActa(): string {
    return 'ACTA-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
}

function obtenerIpCliente(): string {
    foreach (['HTTP_CLIENT_IP','HTTP_X_FORWARDED_FOR','REMOTE_ADDR'] as $key) {
        if (!empty($_SERVER[$key])) {
            $ip = explode(',', (string)$_SERVER[$key])[0];
            return trim($ip);
        }
    }
    return 'N/A';
}

function smtpConfigCorreo(string $nombre, string $default = ''): string {
    if (defined($nombre)) {
        return trim((string)constant($nombre));
    }
    return trim((string)(getenv($nombre) ?: $default));
}

function smtpLeerLinea($socket): string {
    $respuesta = '';
    while (!feof($socket)) {
        $linea = fgets($socket, 515);
        if ($linea === false) {
            break;
        }
        $respuesta .= $linea;
        if (isset($linea[3]) && $linea[3] === ' ') {
            break;
        }
    }
    return $respuesta;
}

function smtpComando($socket, string $comando, array $codigosEsperados): string {
    fwrite($socket, $comando . "\r\n");
    $respuesta = smtpLeerLinea($socket);
    $codigo = (int)substr($respuesta, 0, 3);
    if (!in_array($codigo, $codigosEsperados, true)) {
        throw new RuntimeException('SMTP error ejecutando [' . $comando . ']: ' . trim($respuesta));
    }
    return $respuesta;
}

function enviarCorreoSmtpFirma(string $para, string $asunto, string $html, string &$detalleEnvio): bool {
    $host = smtpConfigCorreo('SMTP_HOST');
    $port = (int)smtpConfigCorreo('SMTP_PORT', '587');
    $user = smtpConfigCorreo('SMTP_USER');
    $pass = smtpConfigCorreo('SMTP_PASS');
    $from = smtpConfigCorreo('SMTP_FROM', $user);
    $fromName = smtpConfigCorreo('SMTP_FROM_NAME', 'Soporte TI');

    if ($host === '' || $port <= 0 || $user === '' || $pass === '' || $from === '') {
        $detalleEnvio = 'Correo real no configurado. Falta configurar config_correo.php con SMTP_HOST, SMTP_PORT, SMTP_USER, SMTP_PASS y SMTP_FROM.';
        return false;
    }

    try {
        $socket = stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 20);
        if (!$socket) {
            $detalleEnvio = 'No se pudo conectar al servidor SMTP: ' . $errstr;
            return false;
        }

        stream_set_timeout($socket, 20);
        smtpLeerLinea($socket);

        smtpComando($socket, 'EHLO soporte.local', [250]);
        smtpComando($socket, 'STARTTLS', [220]);

        if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            fclose($socket);
            $detalleEnvio = 'No se pudo iniciar TLS con el servidor SMTP.';
            return false;
        }

        smtpComando($socket, 'EHLO soporte.local', [250]);
        smtpComando($socket, 'AUTH LOGIN', [334]);
        smtpComando($socket, base64_encode($user), [334]);
        smtpComando($socket, base64_encode($pass), [235]);

        smtpComando($socket, 'MAIL FROM:<' . $from . '>', [250]);
        smtpComando($socket, 'RCPT TO:<' . $para . '>', [250, 251]);
        smtpComando($socket, 'DATA', [354]);

        $fromNameEncoded = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        $asuntoEncoded = '=?UTF-8?B?' . base64_encode($asunto) . '?=';

        $mensaje = '';
        $mensaje .= 'From: ' . $fromNameEncoded . ' <' . $from . ">\r\n";
        $mensaje .= 'To: <' . $para . ">\r\n";
        $mensaje .= 'Subject: ' . $asuntoEncoded . "\r\n";
        $mensaje .= "MIME-Version: 1.0\r\n";
        $mensaje .= "Content-Type: text/html; charset=UTF-8\r\n";
        $mensaje .= "Content-Transfer-Encoding: 8bit\r\n";
        $mensaje .= "\r\n";
        $mensaje .= $html . "\r\n";
        $mensaje .= ".\r\n";

        fwrite($socket, $mensaje);
        $respuesta = smtpLeerLinea($socket);
        $codigo = (int)substr($respuesta, 0, 3);
        if (!in_array($codigo, [250], true)) {
            throw new RuntimeException('SMTP error enviando DATA: ' . trim($respuesta));
        }

        smtpComando($socket, 'QUIT', [221]);
        fclose($socket);

        $detalleEnvio = 'Código enviado al correo ' . $para . '.';
        return true;
    } catch (Throwable $e) {
        if (isset($socket) && is_resource($socket)) {
            fclose($socket);
        }
        $detalleEnvio = 'No se pudo enviar el correo: ' . $e->getMessage();
        return false;
    }
}

function enviarCodigoCorreoFirma(string $correo, string $codigo, array $acta, string &$detalleEnvio): bool {
    $folio = trim((string)($acta['folio'] ?? ''));
    $nombre = trim((string)($acta['usuario_nombre'] ?? ''));
    $asunto = 'Código de verificación para firma de acta';

    $html = '
        <div style="font-family:Arial,Helvetica,sans-serif;color:#111;line-height:1.45;">
            <h2 style="margin:0 0 12px;">Código de verificación</h2>
            <p>Hola ' . htmlspecialchars($nombre ?: 'colaborador', ENT_QUOTES, 'UTF-8') . ',</p>
            <p>Tu código para firmar el acta <b>' . htmlspecialchars($folio, ENT_QUOTES, 'UTF-8') . '</b> es:</p>
            <div style="font-size:28px;font-weight:900;letter-spacing:4px;background:#fff8dd;border:1px solid #ffc107;border-radius:10px;padding:14px 18px;display:inline-block;">' . htmlspecialchars($codigo, ENT_QUOTES, 'UTF-8') . '</div>
            <p>Este código vence en <b>10 minutos</b>.</p>
            <p>Si no solicitaste este código, puedes ignorar este correo.</p>
        </div>
    ';

    return enviarCorreoSmtpFirma($correo, $asunto, $html, $detalleEnvio);
}

try {
    asegurarTablaActasEntrega($pdo);
} catch (Throwable $e) {
    die('Error preparando tabla de actas: ' . h($e->getMessage()));
}

$token = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
if ($token === '') {
    die('Link inválido. Falta token de firma.');
}

$tokenHash = hash('sha256', $token);

$stmt = $pdo->prepare("SELECT * FROM actas_entrega WHERE token_hash = ? LIMIT 1");
$stmt->execute([$tokenHash]);
$acta = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$acta) {
    die('Acta no encontrada o link inválido.');
}

$mensajeOk = '';
$mensajeError = '';
$codigoPrueba = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = trim((string)($_POST['accion'] ?? ''));

    if ($accion === 'enviar_codigo' && ($acta['estado'] ?? '') !== 'firmada') {
        $aceptaDocumento = isset($_POST['acepto_documento']) && (string)$_POST['acepto_documento'] === '1';
        $correoFirma = trim((string)($_POST['correo_firma'] ?? ($acta['usuario_correo'] ?? '')));

        if (!$aceptaDocumento) {
            $mensajeError = 'Debes marcar que estás de acuerdo con el contenido del acta antes de solicitar el código.';
        } elseif ($correoFirma === '' || !filter_var($correoFirma, FILTER_VALIDATE_EMAIL)) {
            $mensajeError = 'Debes ingresar un correo válido para recibir el código.';
        } else {
            try {
                $codigo = (string)random_int(100000, 999999);
                $codigoHash = password_hash($codigo, PASSWORD_DEFAULT);
                $expira = date('Y-m-d H:i:s', time() + (10 * 60));

                $stmtCod = $pdo->prepare("
                    UPDATE actas_entrega
                    SET usuario_correo = ?,
                        acepto_firma_en = NOW(),
                        codigo_hash = ?,
                        codigo_expira = ?,
                        estado = 'codigo_enviado'
                    WHERE id = ?
                ");
                $stmtCod->execute([$correoFirma, $codigoHash, $expira, (int)$acta['id']]);

                $stmt->execute([$tokenHash]);
                $acta = $stmt->fetch(PDO::FETCH_ASSOC);

                $detalleEnvio = '';
                if (enviarCodigoCorreoFirma($correoFirma, $codigo, $acta ?: [], $detalleEnvio)) {
                    $mensajeOk = $detalleEnvio !== '' ? $detalleEnvio : 'Código enviado correctamente.';
                } else {
                    $mensajeError = $detalleEnvio !== '' ? $detalleEnvio : 'No se pudo enviar el código al correo.';
                }
            } catch (Throwable $e) {
                $mensajeError = 'No se pudo generar el código: ' . $e->getMessage();
            }
        }
    }

    if ($accion === 'firmar' && ($acta['estado'] ?? '') !== 'firmada') {
        $codigoIngresado = trim((string)($_POST['codigo'] ?? ''));

        if ($codigoIngresado === '') {
            $mensajeError = 'Debes ingresar el código de verificación.';
        } elseif (empty($acta['codigo_hash']) || empty($acta['codigo_expira'])) {
            $mensajeError = 'Primero debes solicitar un código de verificación.';
        } elseif (strtotime((string)$acta['codigo_expira']) < time()) {
            $mensajeError = 'El código venció. Solicita uno nuevo.';
        } elseif (!password_verify($codigoIngresado, (string)$acta['codigo_hash'])) {
            $mensajeError = 'El código ingresado no es correcto.';
        } else {
            try {
                $codigoValidacion = codigoValidacionActa();
                $firmadoEn = date('Y-m-d H:i:s');
                $ipFirma = obtenerIpCliente();
                $navegadorFirma = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'N/A'), 0, 900);

                $baseHash = implode('|', [
                    $acta['folio'] ?? '',
                    $acta['usuario_nombre'] ?? '',
                    $acta['sucursal'] ?? '',
                    $acta['tipo_equipo'] ?? '',
                    $acta['modelo'] ?? '',
                    $acta['numero_serie'] ?? '',
                    $acta['accesorios'] ?? '',
                    $firmadoEn,
                    $codigoValidacion,
                    $ipFirma
                ]);

                $hashDocumento = hash('sha256', $baseHash);

                $stmtFirmar = $pdo->prepare("
                    UPDATE actas_entrega
                    SET estado = 'firmada',
                        codigo_validacion = ?,
                        firmado_en = ?,
                        ip_firma = ?,
                        navegador_firma = ?,
                        hash_documento = ?,
                        codigo_hash = NULL,
                        codigo_expira = NULL
                    WHERE id = ?
                ");
                $stmtFirmar->execute([
                    $codigoValidacion,
                    $firmadoEn,
                    $ipFirma,
                    $navegadorFirma,
                    $hashDocumento,
                    (int)$acta['id']
                ]);

                $mensajeOk = 'Acta firmada correctamente.';

                $stmt->execute([$tokenHash]);
                $acta = $stmt->fetch(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {
                $mensajeError = 'No se pudo firmar el acta: ' . $e->getMessage();
            }
        }
    }
}

$firmada = (($acta['estado'] ?? '') === 'firmada');
$fechaEntregaTexto = fechaMostrar($acta['fecha_entrega'] ?? '');
$modeloTexto = trim((string)($acta['tipo_equipo'] ?? '') . ' ' . (string)($acta['modelo'] ?? ''));
if ($modeloTexto === '') $modeloTexto = 'Equipo';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Firma Documento - <?= h($acta['folio'] ?? 'Acta') ?></title>
    <style>
        *{box-sizing:border-box;}
        body{
            font-family:Arial,Helvetica,sans-serif;
            margin:0;
            background:#eef2f7;
            color:#111;
            padding:20px;
        }
        .wrap{
            max-width:980px;
            margin:0 auto;
        }
        .top{
            background:#111;
            color:#fff;
            border-radius:14px 14px 0 0;
            border-top:6px solid #ffc107;
            padding:14px 22px;
        }
        .top h1{
            margin:0;
            font-size:20px;
            text-transform:uppercase;
            letter-spacing:.3px;
            line-height:1.1;
        }
        .top p{
            margin:5px 0 0;
            color:#d6d6d6;
            font-weight:700;
            font-size:12px;
            line-height:1.35;
        }
        .panel{
            background:#fff;
            padding:18px 20px 22px;
            border-radius:0 0 14px 14px;
            box-shadow:0 14px 34px rgba(0,0,0,.12);
        }
        .alert{
            border-radius:10px;
            padding:10px 12px;
            font-weight:900;
            margin-bottom:12px;
            font-size:12px;
        }
        .alert.ok{background:#d1fae5;border:1px solid #a7f3d0;color:#065f46;}
        .alert.err{background:#fee2e2;border:1px solid #fecaca;color:#991b1b;}
        .alert.code{background:#fff8dd;border:1px solid #ffc107;color:#111;}

        /* Vista del acta como hoja PDF */
        .acta{
            width:816px;
            min-height:1056px;
            margin:12px auto 18px;
            background:#fff;
            border:1px solid #e5e7eb;
            border-radius:0;
            box-shadow:0 8px 22px rgba(0,0,0,.08);
            padding:38px 52px 34px;
            display:flex;
            flex-direction:column;
        }
        .doc-meta{
            text-align:right;
            font-size:10px;
            color:#333;
            font-weight:900;
            line-height:1.35;
            margin-bottom:22px;
        }
        .title{
            margin:14px auto 28px;
            text-align:center;
            border:1.4px solid #111;
            background:#fff;
            font-weight:900;
            font-size:12px;
            text-transform:uppercase;
            padding:6px 10px;
            width:430px;
            max-width:100%;
            letter-spacing:.2px;
        }
        .intro{
            font-size:11.5px;
            text-align:justify;
            line-height:1.62;
            margin:0 0 22px;
        }
        .section-title{
            font-weight:900;
            margin:0 0 10px;
            font-size:11.5px;
        }
        .bullets{
            font-size:11.5px;
            line-height:1.55;
            margin:0 0 22px 18px;
            padding:0;
        }
        .bullets li{margin:7px 0;}
        .note{
            font-size:11.5px;
            text-align:justify;
            line-height:1.58;
            margin:0 0 20px;
        }
        .firma-simple{
            display:grid;
            grid-template-columns:1fr 1fr;
            gap:72px;
            margin-top:auto;
            padding-top:70px;
            align-items:end;
        }
        .firma-box{
            min-height:118px;
            font-size:10px;
            color:#111;
        }
        .firma-info{
            min-height:42px;
            line-height:1.45;
            margin-bottom:34px;
        }
        .firma-line{
            border-top:1.4px solid #111;
            width:230px;
            margin:0 auto 7px;
        }
        .firma-name{
            text-align:center;
            font-weight:900;
            text-transform:uppercase;
            font-size:10px;
        }
        .firma-role{
            text-align:center;
            font-size:8.2px;
            color:#333;
            font-weight:900;
            text-transform:uppercase;
            margin-top:3px;
        }
        .firma-date{
            text-align:center;
            font-size:9px;
            color:#555;
            margin-top:11px;
        }
        .signed-box{
            border:1.6px solid #16a34a;
            border-radius:10px;
            background:#f0fdf4;
            padding:10px 12px;
            margin-top:24px;
            font-size:10.5px;
            line-height:1.45;
        }
        .signed-box b{color:#065f46;}

        .sign-actions{
            max-width:816px;
            margin:0 auto;
            border:1px solid #e5e7eb;
            border-radius:14px;
            background:#fafafa;
            padding:16px;
        }
        .sign-actions h2{
            margin:0 0 6px;
            font-size:18px;
        }
        .sign-actions p{
            margin:0 0 14px;
            color:#555;
            font-weight:700;
            font-size:13px;
        }
        .consent-box{
            display:flex;
            gap:10px;
            align-items:flex-start;
            border:1px solid #e5e7eb;
            border-radius:12px;
            background:#fff;
            padding:12px;
            margin:12px 0;
            font-size:13px;
            font-weight:900;
            line-height:1.35;
        }
        .consent-box input{
            margin-top:2px;
            width:18px;
            height:18px;
            flex:0 0 auto;
        }
        .email-grid{
            display:grid;
            grid-template-columns:minmax(220px, 1fr) auto;
            gap:10px;
            align-items:end;
            margin-bottom:14px;
        }
        .email-field label{
            display:block;
            font-size:11px;
            font-weight:900;
            color:#555;
            text-transform:uppercase;
            margin-bottom:6px;
        }
        .email-field input{
            width:100%;
            height:44px;
            border:1px solid #d1d5db;
            border-radius:10px;
            padding:0 12px;
            font-size:15px;
            font-weight:900;
        }
        .code-title{
            margin-top:8px;
            font-size:12px;
            font-weight:900;
            color:#555;
            text-transform:uppercase;
        }
        .row{display:flex;gap:10px;flex-wrap:wrap;align-items:center;}
        .row input{
            height:44px;
            border:1px solid #d1d5db;
            border-radius:10px;
            padding:0 12px;
            font-size:16px;
            font-weight:900;
            letter-spacing:3px;
            max-width:190px;
            text-align:center;
        }
        .btn{
            height:44px;
            border:0;
            border-radius:10px;
            padding:0 15px;
            font-weight:900;
            text-transform:uppercase;
            cursor:pointer;
            text-decoration:none;
            display:inline-flex;
            align-items:center;
            justify-content:center;
            gap:8px;
        }
        .btn.yellow{background:#ffc107;color:#111;}
        .btn.dark{background:#111;color:#fff;}
        .btn.gray{background:#e9edf3;color:#111;}
        .muted{
            font-size:12px;
            color:#666;
            font-weight:700;
            margin-top:10px;
        }

        @media(max-width:900px){
            body{padding:10px;}
            .acta{
                width:100%;
                min-height:900px;
                padding:28px 24px;
            }
            .firma-simple{
                grid-template-columns:1fr;
                gap:26px;
                padding-top:40px;
            }
            .row input,.btn{
                width:100%;
                max-width:none;
            }
        }

        @media print{
            @page{size:A4;margin:0;}
            body{background:#fff;padding:0;}
            .top,.sign-actions,.alert,.btn-print{display:none !important;}
            .wrap{max-width:none;margin:0;}
            .panel{box-shadow:none;border-radius:0;padding:0;background:#fff;}
            .acta{
                box-shadow:none;
                border:0;
                width:100%;
                min-height:100vh;
                margin:0;
                padding:38px 52px 34px;
            }
            .signed-box{
                -webkit-print-color-adjust:exact;
                print-color-adjust:exact;
            }
        }
    </style>
</head>
<body>
    <div class="wrap">
        <div class="top">
            <h1>Firma Documento</h1>
            <p>Revisa el acta y confirma la recepción del equipo con código de verificación.</p>
        </div>

        <div class="panel">
            <?php if ($mensajeOk !== ''): ?><div class="alert ok">✓ <?= h($mensajeOk) ?></div><?php endif; ?>
            <?php if ($mensajeError !== ''): ?><div class="alert err">⚠ <?= h($mensajeError) ?></div><?php endif; ?>

            <div class="acta">
                <div class="doc-meta">
                    Folio: <?= h($acta['folio'] ?? 'N/A') ?><br>
                    Fecha: <?= h($fechaEntregaTexto) ?><br>
                    Estado: <?= $firmada ? 'Firmada electrónicamente' : 'Pendiente de firma' ?>
                </div>

                <div class="title">ACTA DE ENTREGA DE EQUIPO</div>

                <p class="intro">
                    Mediante el presente documento, <b>Treck S.A.</b>, con domicilio en <b>Santa Rosa N° 5220</b>,
                    comuna de <b>San Joaquín</b>, ciudad de <b>Santiago</b>, a través del área de <b>Soporte TI</b>,
                    hace entrega al colaborador <b><?= h($acta['usuario_nombre'] ?? '________________') ?></b>,
                    perteneciente a la sucursal <b><?= h($acta['sucursal'] ?? '________________') ?></b>,
                    de un equipo computacional para el desarrollo de sus funciones laborales, quien declara recibirlo
                    en conformidad.
                </p>

                <div class="section-title">Características del equipo:</div>
                <ul class="bullets">
                    <li>1 unidad de <b><?= h(mb_strtoupper($modeloTexto, 'UTF-8')) ?></b>.</li>
                    <?php if (trim((string)($acta['numero_serie'] ?? '')) !== ''): ?>
                        <li><b>Número de serie:</b> <?= h($acta['numero_serie']) ?></li>
                    <?php endif; ?>
                    <li><b>Accesorios entregados:</b> <?= h($acta['accesorios'] ?: 'N/A') ?>.</li>
                </ul>

                <p class="note">
                    Se deja constancia de que el equipo y sus accesorios son entregados bajo cuidado y custodia del colaborador,
                    comprometiéndose a utilizarlos correctamente para fines laborales, mantenerlos en buen estado y no instalar
                    software no autorizado por la empresa.
                </p>

                <p class="note">
                    Asimismo, el colaborador se compromete a devolver el equipo y los accesorios en condiciones adecuadas cuando
                    sean requeridos por la empresa o al término de su relación laboral.
                </p>

                <?php if (trim((string)($acta['observaciones'] ?? '')) !== ''): ?>
                    <p class="note"><b>Observaciones:</b> <?= nl2br(h($acta['observaciones'])) ?></p>
                <?php endif; ?>

                <div class="firma-simple">
                    <div class="firma-box">
                        <div class="firma-info">
                            <b>Treck S.A.</b><br>
                            RUT: 96.542.490-3
                        </div>

                        <div class="firma-line"></div>
                        <div class="firma-name"><?= h($acta['entregado_por'] ?: 'Soporte TI') ?></div>
                        <div class="firma-role">Soporte TI</div>
                        <div class="firma-date">Fecha: <?= h($fechaEntregaTexto) ?></div>
                    </div>

                    <div class="firma-box">
                        <div class="firma-info">
                            <b><?= h($acta['usuario_nombre'] ?: '________________') ?></b><br>
                            Sucursal: <?= h($acta['sucursal'] ?: '________________') ?>
                        </div>

                        <div class="firma-line"></div>
                        <div class="firma-name"><?= h($acta['usuario_nombre'] ?: '________________') ?></div>
                        <div class="firma-role">Colaborador que recibe</div>
                        <div class="firma-date">Fecha: <?= h($fechaEntregaTexto) ?></div>
                    </div>
                </div>

                <?php if ($firmada): ?>
                    <div class="signed-box">
                        <b>Documento firmado electrónicamente</b><br>
                        Firmado por: <?= h($acta['usuario_nombre'] ?? '') ?><br>
                        Fecha y hora de firma: <?= h(date('d-m-Y H:i', strtotime((string)$acta['firmado_en']))) ?><br>
                        Método de validación: Código de verificación<br>
                        Código de validación: <?= h($acta['codigo_validacion'] ?? '') ?><br>
                        IP de firma: <?= h($acta['ip_firma'] ?? '') ?><br>
                        Hash del documento: <?= h($acta['hash_documento'] ?? '') ?>
                    </div>
                <?php endif; ?>
            </div>

            <?php if (!$firmada) { ?>
                <div class="sign-actions">
                    <h2>Firmar electrónicamente</h2>
                    <p>Para aprobar esta acta, marca que estás de acuerdo, confirma tu correo y solicita el código de verificación.</p>

                    <form method="POST" style="margin-bottom:12px;">
                        <input type="hidden" name="token" value="<?= h($token) ?>">
                        <input type="hidden" name="accion" value="enviar_codigo">

                        <label class="consent-box">
                            <input type="checkbox" name="acepto_documento" value="1" required>
                            <span>Estoy de acuerdo con el contenido del acta y declaro que recibo el equipo indicado.</span>
                        </label>

                        <div class="email-grid">
                            <div class="email-field">
                                <label>Correo para recibir el código</label>
                                <input type="email" name="correo_firma" placeholder="correo@empresa.cl" value="<?= h($acta['usuario_correo'] ?? '') ?>" required>
                            </div>
                            <button type="submit" class="btn yellow">Solicitar código</button>
                        </div>
                    </form>

                    <?php if (!empty($acta['codigo_hash'])) { ?>
                        <div class="code-title">Ingresa el código recibido por correo</div>
                        <form method="POST">
                            <input type="hidden" name="token" value="<?= h($token) ?>">
                            <input type="hidden" name="accion" value="firmar">
                            <div class="row">
                                <input type="text" name="codigo" placeholder="000000" maxlength="6" inputmode="numeric" autocomplete="one-time-code">
                                <button type="submit" class="btn dark">Firmar acta</button>
                            </div>
                        </form>
                    <?php } ?>

                    <div class="muted">
                        El código vence en 10 minutos y se envía al correo ingresado.
                    </div>
                </div>
            <?php } else { ?>
                <div class="sign-actions">
                    <h2>Acta firmada</h2>
                    <p>Esta acta ya fue aprobada electrónicamente. Puedes imprimir o guardar el PDF final.</p>
                    <button type="button" class="btn yellow btn-print" onclick="window.print()">Descargar / imprimir acta firmada</button>
                </div>
            <?php } ?>
        </div>
    </div>
</body>
</html>
