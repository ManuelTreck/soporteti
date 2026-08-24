<?php
require_once __DIR__ . '/conexion_publica.php';

date_default_timezone_set('America/Santiago');

function h($v): string {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function fecha_mostrar($fecha, bool $hora = false): string {
    $fecha = trim((string)$fecha);
    if ($fecha === '' || $fecha === '0000-00-00') return date($hora ? 'd-m-Y H:i' : 'd-m-Y');
    $ts = strtotime($fecha);
    return $ts ? date($hora ? 'd-m-Y H:i' : 'd-m-Y', $ts) : $fecha;
}

function codigo_validacion(): string {
    return 'ACTA-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
}

function ip_cliente(): string {
    foreach (['HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $key) {
        if (!empty($_SERVER[$key])) {
            return trim(explode(',', (string)$_SERVER[$key])[0]);
        }
    }
    return 'N/A';
}

function smtp_value(string $name, string $default = ''): string {
    return defined($name) ? trim((string)constant($name)) : $default;
}

function enviar_codigo(string $para, string $codigo, array $acta, string &$detalle): bool {
    $host = smtp_value('SMTP_HOST');
    $port = (int)smtp_value('SMTP_PORT', '587');
    $user = smtp_value('SMTP_USER');
    $pass = smtp_value('SMTP_PASS');
    $from = smtp_value('SMTP_FROM', $user);
    $fromName = smtp_value('SMTP_FROM_NAME', 'Soporte TI');

    if ($host === '' || $port <= 0 || $user === '' || $pass === '' || $from === '') {
        $detalle = 'Correo no configurado en el servidor publico.';
        return false;
    }

    $folio = h($acta['folio'] ?? '');
    $nombre = h($acta['usuario_nombre'] ?? 'colaborador');
    $subject = 'Codigo de verificacion para firma de acta';
    $html = "<div style=\"font-family:Arial,Helvetica,sans-serif;color:#111;line-height:1.45;\">
        <h2>Codigo de verificacion</h2>
        <p>Hola {$nombre},</p>
        <p>Tu codigo para firmar el acta <b>{$folio}</b> es:</p>
        <div style=\"font-size:28px;font-weight:900;letter-spacing:4px;background:#fff8dd;border:1px solid #ffc107;border-radius:10px;padding:14px 18px;display:inline-block;\">" . h($codigo) . "</div>
        <p>Este codigo vence en <b>10 minutos</b>.</p>
    </div>";

    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/html; charset=UTF-8',
        'From: ' . $fromName . ' <' . $from . '>',
    ];

    $ok = mail($para, '=?UTF-8?B?' . base64_encode($subject) . '?=', $html, implode("\r\n", $headers));
    $detalle = $ok ? 'Codigo enviado al correo ' . $para . '.' : 'No se pudo enviar el correo.';
    return $ok;
}

$token = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
if ($token === '') {
    http_response_code(404);
    die('Link invalido.');
}

$tokenHash = hash('sha256', $token);
$stmt = $pdo->prepare("SELECT * FROM actas_publicas WHERE token_hash = ? LIMIT 1");
$stmt->execute([$tokenHash]);
$acta = $stmt->fetch();

if (!$acta) {
    http_response_code(404);
    die('Acta no encontrada o link invalido.');
}

$mensajeOk = '';
$mensajeError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($acta['estado'] ?? '') !== 'firmada') {
    $accion = trim((string)($_POST['accion'] ?? ''));

    if ($accion === 'enviar_codigo') {
        $acepta = isset($_POST['acepto_documento']) && (string)$_POST['acepto_documento'] === '1';
        $correo = trim((string)($_POST['correo_firma'] ?? ($acta['usuario_correo'] ?? '')));

        if (!$acepta) {
            $mensajeError = 'Debes aceptar el contenido del acta antes de solicitar el codigo.';
        } elseif ($correo === '' || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            $mensajeError = 'Debes ingresar un correo valido.';
        } else {
            $codigo = (string)random_int(100000, 999999);
            $codigoHash = password_hash($codigo, PASSWORD_DEFAULT);
            $expira = date('Y-m-d H:i:s', time() + 600);

            $upd = $pdo->prepare("UPDATE actas_publicas SET usuario_correo = ?, acepto_firma_en = NOW(), codigo_hash = ?, codigo_expira = ?, estado = 'codigo_enviado' WHERE id = ?");
            $upd->execute([$correo, $codigoHash, $expira, (int)$acta['id']]);

            $stmt->execute([$tokenHash]);
            $acta = $stmt->fetch();

            $detalle = '';
            if (defined('FIRMAS_MODO_PRUEBA') && FIRMAS_MODO_PRUEBA) {
                $mensajeOk = 'Modo prueba activo. Codigo para firmar: ' . $codigo;
            } elseif (enviar_codigo($correo, $codigo, $acta ?: [], $detalle)) {
                $mensajeOk = $detalle;
            } else {
                $mensajeError = $detalle;
            }
        }
    }

    if ($accion === 'firmar') {
        $codigo = trim((string)($_POST['codigo'] ?? ''));

        if ($codigo === '') {
            $mensajeError = 'Debes ingresar el codigo de verificacion.';
        } elseif (empty($acta['codigo_hash']) || empty($acta['codigo_expira'])) {
            $mensajeError = 'Primero debes solicitar un codigo.';
        } elseif (strtotime((string)$acta['codigo_expira']) < time()) {
            $mensajeError = 'El codigo vencio. Solicita uno nuevo.';
        } elseif (!password_verify($codigo, (string)$acta['codigo_hash'])) {
            $mensajeError = 'El codigo ingresado no es correcto.';
        } else {
            $firmadoEn = date('Y-m-d H:i:s');
            $ip = ip_cliente();
            $codigoValidacion = codigo_validacion();
            $hashDocumento = hash('sha256', implode('|', [
                $acta['folio'] ?? '',
                $acta['usuario_nombre'] ?? '',
                $acta['sucursal'] ?? '',
                $acta['tipo_equipo'] ?? '',
                $acta['modelo'] ?? '',
                $acta['numero_serie'] ?? '',
                $acta['accesorios'] ?? '',
                $firmadoEn,
                $codigoValidacion,
                $ip,
            ]));

            $upd = $pdo->prepare("
                UPDATE actas_publicas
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
            $upd->execute([
                $codigoValidacion,
                $firmadoEn,
                $ip,
                substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'N/A'), 0, 900),
                $hashDocumento,
                (int)$acta['id'],
            ]);

            $mensajeOk = 'Acta firmada correctamente.';
            $stmt->execute([$tokenHash]);
            $acta = $stmt->fetch();
        }
    }
}

$firmada = (($acta['estado'] ?? '') === 'firmada');
$fecha = fecha_mostrar($acta['fecha_entrega'] ?? '');
$modelo = trim((string)($acta['tipo_equipo'] ?? '') . ' ' . (string)($acta['modelo'] ?? ''));
if ($modelo === '') $modelo = 'Equipo';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Firma de acta <?= h($acta['folio'] ?? '') ?></title>
    <style>
        *{box-sizing:border-box}body{font-family:Arial,Helvetica,sans-serif;margin:0;background:#eef2f7;color:#111;padding:18px}.wrap{max-width:980px;margin:0 auto}.top{background:#111;color:#fff;border-top:6px solid #ffc107;padding:14px 20px}.top h1{margin:0;font-size:20px;text-transform:uppercase}.top p{margin:5px 0 0;color:#ddd;font-weight:700;font-size:12px}.panel{background:#fff;padding:18px 20px 22px;box-shadow:0 14px 34px rgba(0,0,0,.12)}.alert{border-radius:8px;padding:10px 12px;font-weight:900;margin-bottom:12px;font-size:12px}.ok{background:#d1fae5;border:1px solid #a7f3d0;color:#065f46}.err{background:#fee2e2;border:1px solid #fecaca;color:#991b1b}.acta{width:816px;min-height:1056px;margin:12px auto 18px;background:#fff;border:1px solid #e5e7eb;padding:38px 52px 34px;display:flex;flex-direction:column}.doc-meta{text-align:right;font-size:10px;color:#333;font-weight:900;line-height:1.35;margin-bottom:22px}.title{margin:14px auto 28px;text-align:center;border:1.4px solid #111;font-weight:900;font-size:12px;text-transform:uppercase;padding:6px 10px;width:430px;max-width:100%}.intro,.note{font-size:11.5px;text-align:justify;line-height:1.62;margin:0 0 22px}.section-title{font-weight:900;margin:0 0 10px;font-size:11.5px}.bullets{font-size:11.5px;line-height:1.55;margin:0 0 22px 18px;padding:0}.bullets li{margin:7px 0}.firma-simple{display:grid;grid-template-columns:1fr 1fr;gap:72px;margin-top:auto;padding-top:70px;align-items:end}.firma-box{min-height:118px;font-size:10px}.firma-info{min-height:42px;line-height:1.45;margin-bottom:34px}.firma-line{border-top:1.4px solid #111;width:230px;margin:0 auto 7px}.firma-name{text-align:center;font-weight:900;text-transform:uppercase;font-size:10px}.firma-role{text-align:center;font-size:8.2px;color:#333;font-weight:900;text-transform:uppercase;margin-top:3px}.firma-date{text-align:center;font-size:9px;color:#555;margin-top:11px}.signed-box{border:1.6px solid #16a34a;border-radius:10px;background:#f0fdf4;padding:10px 12px;margin-top:24px;font-size:10.5px;line-height:1.45}.sign-actions{max-width:816px;margin:0 auto;border:1px solid #e5e7eb;border-radius:10px;background:#fafafa;padding:16px}.sign-actions h2{margin:0 0 6px;font-size:18px}.sign-actions p{margin:0 0 14px;color:#555;font-weight:700;font-size:13px}.consent-box{display:flex;gap:10px;align-items:flex-start;border:1px solid #e5e7eb;border-radius:8px;background:#fff;padding:12px;margin:12px 0;font-size:13px;font-weight:900;line-height:1.35}.consent-box input{margin-top:2px;width:18px;height:18px}.email-grid{display:grid;grid-template-columns:minmax(220px,1fr) auto;gap:10px;align-items:end;margin-bottom:14px}.email-field label{display:block;font-size:11px;font-weight:900;color:#555;text-transform:uppercase;margin-bottom:6px}.email-field input,.row input{height:44px;border:1px solid #d1d5db;border-radius:8px;padding:0 12px;font-size:15px;font-weight:900}.email-field input{width:100%}.row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}.row input{letter-spacing:3px;max-width:190px;text-align:center}.btn{height:44px;border:0;border-radius:8px;padding:0 15px;font-weight:900;text-transform:uppercase;cursor:pointer}.yellow{background:#ffc107;color:#111}.dark{background:#111;color:#fff}.muted{font-size:12px;color:#666;font-weight:700;margin-top:10px}@media(max-width:900px){body{padding:10px}.acta{width:100%;min-height:900px;padding:28px 24px}.firma-simple{grid-template-columns:1fr;gap:26px;padding-top:40px}.email-grid{grid-template-columns:1fr}.row input,.btn{width:100%;max-width:none}}@media print{@page{size:A4;margin:0}body{background:#fff;padding:0}.top,.sign-actions,.alert{display:none!important}.wrap{max-width:none}.panel{box-shadow:none;padding:0}.acta{border:0;width:100%;min-height:100vh;margin:0;padding:38px 52px 34px}}
    </style>
</head>
<body>
<div class="wrap">
    <div class="top">
        <h1>Firma de acta</h1>
        <p>Revisa el documento y confirma la recepcion del equipo.</p>
    </div>
    <div class="panel">
        <?php if ($mensajeOk !== ''): ?><div class="alert ok"><?= h($mensajeOk) ?></div><?php endif; ?>
        <?php if ($mensajeError !== ''): ?><div class="alert err"><?= h($mensajeError) ?></div><?php endif; ?>

        <div class="acta">
            <div class="doc-meta">
                Folio: <?= h($acta['folio'] ?? 'N/A') ?><br>
                Fecha: <?= h($fecha) ?><br>
                Estado: <?= $firmada ? 'Firmada electronicamente' : 'Pendiente de firma' ?>
            </div>
            <div class="title">ACTA DE ENTREGA DE EQUIPO</div>
            <p class="intro">
                Mediante el presente documento, <b>Treck S.A.</b>, con domicilio en <b>Santa Rosa N 5220</b>,
                comuna de <b>San Joaquin</b>, ciudad de <b>Santiago</b>, a traves del area de <b>Soporte TI</b>,
                hace entrega al colaborador <b><?= h($acta['usuario_nombre'] ?? '________________') ?></b>,
                perteneciente a la sucursal <b><?= h($acta['sucursal'] ?? '________________') ?></b>,
                de un equipo computacional para el desarrollo de sus funciones laborales, quien declara recibirlo en conformidad.
            </p>
            <div class="section-title">Caracteristicas del equipo:</div>
            <ul class="bullets">
                <li>1 unidad de <b><?= h(mb_strtoupper($modelo, 'UTF-8')) ?></b>.</li>
                <?php if (trim((string)($acta['numero_serie'] ?? '')) !== ''): ?>
                    <li><b>Numero de serie:</b> <?= h($acta['numero_serie']) ?></li>
                <?php endif; ?>
                <li><b>Accesorios entregados:</b> <?= h($acta['accesorios'] ?: 'N/A') ?>.</li>
            </ul>
            <p class="note">Se deja constancia de que el equipo y sus accesorios son entregados bajo cuidado y custodia del colaborador, comprometiendose a utilizarlos correctamente para fines laborales, mantenerlos en buen estado y no instalar software no autorizado por la empresa.</p>
            <p class="note">Asimismo, el colaborador se compromete a devolver el equipo y los accesorios en condiciones adecuadas cuando sean requeridos por la empresa o al termino de su relacion laboral.</p>
            <?php if (trim((string)($acta['observaciones'] ?? '')) !== ''): ?>
                <p class="note"><b>Observaciones:</b> <?= nl2br(h($acta['observaciones'])) ?></p>
            <?php endif; ?>
            <div class="firma-simple">
                <div class="firma-box">
                    <div class="firma-info"><b>Treck S.A.</b><br>RUT: 96.542.490-3</div>
                    <div class="firma-line"></div>
                    <div class="firma-name"><?= h($acta['entregado_por'] ?: 'Soporte TI') ?></div>
                    <div class="firma-role">Soporte TI</div>
                    <div class="firma-date">Fecha: <?= h($fecha) ?></div>
                </div>
                <div class="firma-box">
                    <div class="firma-info"><b><?= h($acta['usuario_nombre'] ?: '________________') ?></b><br>Sucursal: <?= h($acta['sucursal'] ?: '________________') ?></div>
                    <div class="firma-line"></div>
                    <div class="firma-name"><?= h($acta['usuario_nombre'] ?: '________________') ?></div>
                    <div class="firma-role">Colaborador que recibe</div>
                    <div class="firma-date">Fecha: <?= h($fecha) ?></div>
                </div>
            </div>
            <?php if ($firmada): ?>
                <div class="signed-box">
                    <b>Documento firmado electronicamente</b><br>
                    Firmado por: <?= h($acta['usuario_nombre'] ?? '') ?><br>
                    Fecha y hora de firma: <?= h(fecha_mostrar($acta['firmado_en'] ?? '', true)) ?><br>
                    Metodo de validacion: Codigo de verificacion<br>
                    Codigo de validacion: <?= h($acta['codigo_validacion'] ?? '') ?><br>
                    IP de firma: <?= h($acta['ip_firma'] ?? '') ?><br>
                    Hash del documento: <?= h($acta['hash_documento'] ?? '') ?>
                </div>
            <?php endif; ?>
        </div>

        <?php if (!$firmada): ?>
            <div class="sign-actions">
                <h2>Firmar electronicamente</h2>
                <p>Marca conformidad, confirma tu correo y solicita el codigo de verificacion.</p>
                <form method="POST">
                    <input type="hidden" name="token" value="<?= h($token) ?>">
                    <input type="hidden" name="accion" value="enviar_codigo">
                    <label class="consent-box">
                        <input type="checkbox" name="acepto_documento" value="1" required>
                        <span>Estoy de acuerdo con el contenido del acta y declaro que recibo el equipo indicado.</span>
                    </label>
                    <div class="email-grid">
                        <div class="email-field">
                            <label>Correo para recibir el codigo</label>
                            <input type="email" name="correo_firma" value="<?= h($acta['usuario_correo'] ?? '') ?>" required>
                        </div>
                        <button type="submit" class="btn yellow">Solicitar codigo</button>
                    </div>
                </form>
                <?php if (!empty($acta['codigo_hash'])): ?>
                    <form method="POST">
                        <input type="hidden" name="token" value="<?= h($token) ?>">
                        <input type="hidden" name="accion" value="firmar">
                        <div class="row">
                            <input type="text" name="codigo" placeholder="000000" maxlength="6" inputmode="numeric" autocomplete="one-time-code">
                            <button type="submit" class="btn dark">Firmar acta</button>
                        </div>
                    </form>
                <?php endif; ?>
                <div class="muted">El codigo vence en 10 minutos.</div>
            </div>
        <?php else: ?>
            <div class="sign-actions">
                <h2>Acta firmada</h2>
                <p>Esta acta ya fue aprobada electronicamente.</p>
                <button type="button" class="btn yellow" onclick="window.print()">Descargar / imprimir</button>
            </div>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
