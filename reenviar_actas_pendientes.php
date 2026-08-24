<?php
/*
   Reenvío automático de actas pendientes de firma.
   Archivo: C:\xampp\htdocs\soporte\reenviar_actas_pendientes.php

   Programador de tareas recomendado:
   Programa:  C:\xampp\php\php.exe
   Argumento: C:\xampp\htdocs\soporte\reenviar_actas_pendientes.php
   Iniciar en: C:\xampp\htdocs\soporte
*/

require __DIR__ . '/conexion.php';
if (file_exists(__DIR__ . '/config_correo.php')) {
    require __DIR__ . '/config_correo.php';
}

date_default_timezone_set('America/Santiago');
try { $pdo->exec("SET time_zone = '-04:00'"); } catch (Throwable $e) {}

function cliTieneArg(string $arg): bool {
    global $argv;
    if (!is_array($argv ?? null)) return false;
    return in_array($arg, $argv, true);
}

function cliArgValor(string $prefijo): string {
    global $argv;
    if (!is_array($argv ?? null)) return '';
    foreach ($argv as $arg) {
        if (strpos($arg, $prefijo) === 0) return substr($arg, strlen($prefijo));
    }
    return '';
}

function h($v): string {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function fechaActaCorreo($fecha, bool $conHora = false): string {
    $fecha = trim((string)($fecha ?? ''));
    if ($fecha === '' || $fecha === '0000-00-00' || strtoupper($fecha) === 'NULL') return 'N/A';
    $ts = strtotime($fecha);
    if (!$ts) return $fecha;
    return date($conHora ? 'd-m-Y H:i' : 'd-m-Y', $ts);
}

function asegurarColumnasRecordatorioActas(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS actas_entrega (
        id INT AUTO_INCREMENT PRIMARY KEY,
        folio VARCHAR(80) NOT NULL,
        token_hash CHAR(64) NOT NULL UNIQUE,
        token_public VARCHAR(160) DEFAULT NULL,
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
        ultimo_recordatorio_en DATETIME DEFAULT NULL,
        recordatorios_enviados INT NOT NULL DEFAULT 0,
        firmado_en DATETIME DEFAULT NULL,
        ip_firma VARCHAR(80) DEFAULT NULL,
        navegador_firma TEXT DEFAULT NULL,
        hash_documento CHAR(64) DEFAULT NULL,
        creado_en DATETIME DEFAULT CURRENT_TIMESTAMP,
        actualizado_en DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_estado (estado),
        KEY idx_folio (folio),
        KEY idx_usuario (usuario_nombre)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $alters = [
        "ALTER TABLE actas_entrega ADD COLUMN token_public VARCHAR(160) DEFAULT NULL AFTER token_hash",
        "ALTER TABLE actas_entrega ADD COLUMN usuario_celular VARCHAR(50) DEFAULT NULL AFTER usuario_correo",
        "ALTER TABLE actas_entrega ADD COLUMN acepto_firma_en DATETIME DEFAULT NULL AFTER codigo_validacion",
        "ALTER TABLE actas_entrega ADD COLUMN ultimo_recordatorio_en DATETIME DEFAULT NULL AFTER acepto_firma_en",
        "ALTER TABLE actas_entrega ADD COLUMN recordatorios_enviados INT NOT NULL DEFAULT 0 AFTER ultimo_recordatorio_en"
    ];
    foreach ($alters as $sql) {
        try { $pdo->exec($sql); }
        catch (Throwable $e) {
            $msg = strtolower($e->getMessage());
            if (strpos($msg, 'duplicate column') === false && strpos($msg, 'duplicado') === false && strpos($msg, 'ya existe') === false) {
                throw $e;
            }
        }
    }
}

function esUrlLocalActas(string $baseUrl): bool {
    $host = parse_url($baseUrl, PHP_URL_HOST) ?: '';
    $hostPlano = strtolower((string)preg_replace('/:\d+$/', '', $host));
    if ($hostPlano === '') return true;
    if (in_array($hostPlano, ['localhost', '127.0.0.1', '::1'], true)) return true;
    if (preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[0-1])\.)/', $hostPlano)) return true;
    return false;
}

function guardarUrlPublicaSiCorresponde(string $baseUrl): void {
    $baseUrl = rtrim(trim($baseUrl), '/');
    if ($baseUrl !== '' && !esUrlLocalActas($baseUrl)) {
        $dir = __DIR__ . '/data';
        if (!is_dir($dir)) @mkdir($dir, 0777, true);
        @file_put_contents($dir . '/url_publica_soporte.txt', $baseUrl);
    }
}

function leerUrlPublicaCacheActas(): string {
    $cache = __DIR__ . '/data/url_publica_soporte.txt';
    if (!is_file($cache)) return '';
    $contenido = rtrim(trim((string)file_get_contents($cache)), '/');
    if ($contenido !== '' && !esUrlLocalActas($contenido)) return $contenido;
    return '';
}

function baseUrlSoporteRecordatorio(): string {
    /*
       Prioridad de URL:
       1) --base-url=https://.../soporte para Programador de tareas.
       2) ?base_url=https://.../soporte al probar desde navegador.
       3) Host actual si estás entrando desde Cloudflare/dominio público.
       4) Última URL pública guardada en data/url_publica_soporte.txt.
       5) ACTAS_FIRMA_BASE_URL en config_correo.php como respaldo.

       Esto evita mandar correos con links http://localhost/soporte, porque el colaborador no podría abrirlos.
       También evita quedar pegado a una URL vieja de trycloudflare si el túnel cambió.
    */
    $baseArg = cliArgValor('--base-url=');
    if ($baseArg !== '') {
        $base = rtrim($baseArg, '/');
        guardarUrlPublicaSiCorresponde($base);
        return $base;
    }

    if (!empty($_GET['base_url'] ?? '')) {
        $base = rtrim((string)$_GET['base_url'], '/');
        guardarUrlPublicaSiCorresponde($base);
        return $base;
    }

    $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($host !== '') {
        $scriptDir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/soporte/reenviar_actas_pendientes.php')));
        $scriptDir = rtrim($scriptDir, '/');
        if ($scriptDir === '' || $scriptDir === '.' || $scriptDir === '/') $scriptDir = '/soporte';
        $forwardedProto = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') || $forwardedProto === 'https' || stripos($host, 'trycloudflare.com') !== false;
        $base = ($https ? 'https' : 'http') . '://' . $host . $scriptDir;
        if (!esUrlLocalActas($base)) {
            guardarUrlPublicaSiCorresponde($base);
            return rtrim($base, '/');
        }
    }

    $cachePublica = leerUrlPublicaCacheActas();
    if ($cachePublica !== '') return $cachePublica;

    if (defined('ACTAS_FIRMA_BASE_URL') && trim((string)ACTAS_FIRMA_BASE_URL) !== '') {
        $base = rtrim((string)ACTAS_FIRMA_BASE_URL, '/');
        guardarUrlPublicaSiCorresponde($base);
        return $base;
    }

    return 'http://localhost/soporte';
}

function linkFirmaActaRecordatorio(string $token): string {
    return baseUrlSoporteRecordatorio() . '/firmar_acta.php?token=' . urlencode($token);
}

function smtpLeer($fp): string {
    $data = '';
    while (($line = fgets($fp, 515)) !== false) {
        $data .= $line;
        if (isset($line[3]) && $line[3] === ' ') break;
    }
    return $data;
}

function smtpCmd($fp, string $cmd, array $okCodes): string {
    fwrite($fp, $cmd . "\r\n");
    $resp = smtpLeer($fp);
    $code = substr($resp, 0, 3);
    if (!in_array($code, $okCodes, true)) {
        throw new RuntimeException('SMTP error ' . trim($resp) . ' al ejecutar: ' . $cmd);
    }
    return $resp;
}

function emailLimpio($email): string {
    $email = trim((string)$email);
    return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
}

function smtpEnviarCorreo(string $to, string $toName, string $subject, string $html, string $text): void {
    $host = defined('SMTP_HOST') ? SMTP_HOST : 'smtp.office365.com';
    $port = defined('SMTP_PORT') ? (int)SMTP_PORT : 587;
    $user = defined('SMTP_USER') ? SMTP_USER : '';
    $pass = defined('SMTP_PASS') ? SMTP_PASS : '';
    $from = defined('SMTP_FROM') ? SMTP_FROM : $user;
    $fromName = defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'Soporte TI - Treck S.A.';
    $replyTo = defined('SMTP_REPLY_TO') ? SMTP_REPLY_TO : $from;
    $replyToName = defined('SMTP_REPLY_TO_NAME') ? SMTP_REPLY_TO_NAME : $fromName;
    $ehlo = defined('SMTP_EHLO') ? SMTP_EHLO : 'treck.cl';

    if ($user === '' || $pass === '' || $from === '') {
        throw new RuntimeException('Faltan credenciales SMTP en config_correo.php.');
    }

    $to = emailLimpio($to);
    if ($to === '') throw new RuntimeException('Correo destinatario inválido.');

    $ctx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]]);
    $fp = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 30, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) throw new RuntimeException('No se pudo conectar SMTP: ' . $errstr . ' (' . $errno . ')');
    stream_set_timeout($fp, 30);

    try {
        $saludo = smtpLeer($fp);
        if (substr($saludo, 0, 3) !== '220') throw new RuntimeException('SMTP no respondió 220: ' . trim($saludo));
        smtpCmd($fp, 'EHLO ' . $ehlo, ['250']);
        smtpCmd($fp, 'STARTTLS', ['220']);
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            throw new RuntimeException('No se pudo iniciar STARTTLS.');
        }
        smtpCmd($fp, 'EHLO ' . $ehlo, ['250']);
        smtpCmd($fp, 'AUTH LOGIN', ['334']);
        smtpCmd($fp, base64_encode($user), ['334']);
        smtpCmd($fp, base64_encode($pass), ['235']);
        smtpCmd($fp, 'MAIL FROM:<' . $from . '>', ['250']);
        smtpCmd($fp, 'RCPT TO:<' . $to . '>', ['250', '251']);
        smtpCmd($fp, 'DATA', ['354']);

        $boundary = 'b_' . bin2hex(random_bytes(12));
        $subjectEncoded = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $toHeaderName = $toName !== '' ? mb_encode_mimeheader($toName, 'UTF-8') . ' <' . $to . '>' : '<' . $to . '>';
        $fromHeader = mb_encode_mimeheader($fromName, 'UTF-8') . ' <' . $from . '>';
        $replyHeader = mb_encode_mimeheader($replyToName, 'UTF-8') . ' <' . $replyTo . '>';

        $headers = [];
        $headers[] = 'Date: ' . date('r');
        $headers[] = 'From: ' . $fromHeader;
        $headers[] = 'To: ' . $toHeaderName;
        $headers[] = 'Reply-To: ' . $replyHeader;
        $headers[] = 'Subject: ' . $subjectEncoded;
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
        $headers[] = 'X-Mailer: Soporte TI Treck';

        $body = implode("\r\n", $headers) . "\r\n\r\n";
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $text . "\r\n\r\n";
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $html . "\r\n\r\n";
        $body .= '--' . $boundary . "--\r\n";

        $body = preg_replace('/(^|\r\n)\./', '$1..', $body);
        fwrite($fp, $body . "\r\n.\r\n");
        $resp = smtpLeer($fp);
        if (!in_array(substr($resp, 0, 3), ['250'], true)) {
            throw new RuntimeException('SMTP error enviando DATA: ' . trim($resp));
        }
        smtpCmd($fp, 'QUIT', ['221']);
    } finally {
        fclose($fp);
    }
}

function cuerpoRecordatorioActa(array $a, string $link): array {
    $nombre = trim((string)($a['usuario_nombre'] ?? '')) ?: 'colaborador';
    $folio = trim((string)($a['folio'] ?? ''));
    $tipo = trim((string)($a['tipo_equipo'] ?? 'Equipo')) ?: 'Equipo';
    $modelo = trim((string)($a['modelo'] ?? ''));
    $serie = trim((string)($a['numero_serie'] ?? ''));
    $equipoTxt = trim($tipo . ($modelo !== '' ? ' ' . $modelo : ''));
    if ($equipoTxt === '') $equipoTxt = 'equipo';

    $subject = 'Recordatorio: firma pendiente de acta de entrega de equipo';
    $text = "Hola {$nombre},\n\n"
        . "Tienes pendiente la firma del acta de entrega {$folio} del equipo {$equipoTxt}.\n\n"
        . "Para revisar y firmar, abre este enlace:\n{$link}\n\n"
        . "Si el enlace no abre al hacer clic, copia y pega la URL completa en el navegador.\n\n"
        . "Este recordatorio se genera automáticamente mientras el acta no esté firmada.";

    $html = '<!doctype html><html><body style="margin:0;padding:0;background:#f3f4f6;font-family:Arial,Helvetica,sans-serif;color:#111;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f6;padding:24px 0;"><tr><td align="center">'
        . '<table role="presentation" width="640" cellpadding="0" cellspacing="0" style="width:640px;max-width:94%;background:#ffffff;border-radius:14px;overflow:hidden;border-top:6px solid #ffc107;box-shadow:0 8px 24px rgba(0,0,0,.10);">'
        . '<tr><td style="background:#111;color:#ffc107;padding:20px 24px;font-size:22px;font-weight:900;text-transform:uppercase;">Firma pendiente de acta</td></tr>'
        . '<tr><td style="padding:24px;color:#111;font-size:15px;line-height:1.45;">'
        . '<p style="margin:0 0 14px;">Hola <b>' . h($nombre) . '</b>,</p>'
        . '<p style="margin:0 0 16px;">Te recordamos que tienes pendiente la firma del acta de entrega del equipo.</p>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin:12px 0 18px;font-size:14px;">'
        . '<tr><td style="padding:9px;border:1px solid #ddd;background:#fafafa;font-weight:900;width:150px;">Folio</td><td style="padding:9px;border:1px solid #ddd;">' . h($folio) . '</td></tr>'
        . '<tr><td style="padding:9px;border:1px solid #ddd;background:#fafafa;font-weight:900;">Equipo</td><td style="padding:9px;border:1px solid #ddd;">' . h($equipoTxt) . '</td></tr>'
        . '<tr><td style="padding:9px;border:1px solid #ddd;background:#fafafa;font-weight:900;">N° Serie</td><td style="padding:9px;border:1px solid #ddd;">' . h($serie !== '' ? $serie : 'N/A') . '</td></tr>'
        . '<tr><td style="padding:9px;border:1px solid #ddd;background:#fafafa;font-weight:900;">Fecha acta</td><td style="padding:9px;border:1px solid #ddd;">' . h(fechaActaCorreo($a['fecha_entrega'] ?? '')) . '</td></tr>'
        . '</table>'
        . '<p style="margin:18px 0;text-align:center;"><a href="' . h($link) . '" style="display:inline-block;background:#a36b00;color:#ffffff;text-decoration:none;padding:14px 22px;border-radius:9px;font-weight:900;">Abrir y firmar acta</a></p>'
        . '<p style="margin:16px 0 8px;font-weight:900;">Si el botón no abre, copia y pega este enlace completo en tu navegador:</p>'
        . '<p style="margin:0;word-break:break-all;color:#0f5cc0;">' . h($link) . '</p>'
        . '<p style="margin:18px 0 0;color:#555;font-size:12px;">Este recordatorio se genera automáticamente mientras el acta no esté firmada.</p>'
        . '</td></tr></table>'
        . '</td></tr></table></body></html>';

    return [$subject, $html, $text];
}

$esCli = PHP_SAPI === 'cli';
$soloProbar = ($esCli && cliTieneArg('--probar')) || (!$esCli && (isset($_GET['probar']) || !isset($_GET['enviar'])));
$forzar = ($esCli && cliTieneArg('--forzar')) || (!$esCli && isset($_GET['forzar']));
$limite = (int)(cliArgValor('--limite=') ?: ($_GET['limite'] ?? 200));
if ($limite <= 0 || $limite > 500) $limite = 200;

try {
    asegurarColumnasRecordatorioActas($pdo);

    // Temporal para pruebas: no bloquear reenvios por fecha.
    // Mientras el acta no este firmada y tenga correo, se puede reenviar.
    $whereDuplicado = '1=1';
    $stmt = $pdo->prepare("SELECT * FROM actas_entrega
        WHERE LOWER(TRIM(COALESCE(estado,''))) <> 'firmada'
          AND usuario_correo IS NOT NULL
          AND TRIM(usuario_correo) <> ''
          AND $whereDuplicado
        ORDER BY creado_en ASC, id ASC
        LIMIT " . $limite);
    $stmt->execute();
    $actas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $base = baseUrlSoporteRecordatorio();
    $permitirLocalhost = ($esCli && cliTieneArg('--permitir-localhost')) || (!$esCli && isset($_GET['permitir_localhost']));
    $baseLocalNoValida = esUrlLocalActas($base) && !$permitirLocalhost;
    $enviados = 0;
    $omitidos = 0;
    $errores = [];
    $detalle = [];

    if (!$soloProbar && $baseLocalNoValida) {
        $errores[] = 'No se enviaron correos porque la URL base sigue siendo local (' . $base . '). Abre el portal con la URL pública de Cloudflare o define ACTAS_FIRMA_BASE_URL en config_correo.php.';
        $soloProbar = true;
    }

    foreach ($actas as $a) {
        $id = (int)($a['id'] ?? 0);
        $correo = emailLimpio($a['usuario_correo'] ?? '');
        if ($id <= 0 || $correo === '') { $omitidos++; continue; }

        $token = trim((string)($a['token_public'] ?? ''));
        if ($token === '') {
            $token = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $token);
            $pdo->prepare("UPDATE actas_entrega SET token_public = ?, token_hash = ?, estado = CASE WHEN estado = 'firmada' THEN estado ELSE 'pendiente' END WHERE id = ? AND LOWER(TRIM(COALESCE(estado,''))) <> 'firmada'")
                ->execute([$token, $tokenHash, $id]);
            $a['token_public'] = $token;
            $a['token_hash'] = $tokenHash;
        }

        $link = linkFirmaActaRecordatorio($token);
        [$subject, $html, $text] = cuerpoRecordatorioActa($a, $link);

        if ($soloProbar) {
            $detalle[] = ['folio' => $a['folio'] ?? '', 'nombre' => $a['usuario_nombre'] ?? '', 'correo' => $correo, 'link' => $link, 'estado' => 'Detectada'];
            continue;
        }

        try {
            smtpEnviarCorreo($correo, (string)($a['usuario_nombre'] ?? ''), $subject, $html, $text);
            $pdo->prepare("UPDATE actas_entrega
                SET ultimo_recordatorio_en = NOW(),
                    recordatorios_enviados = COALESCE(recordatorios_enviados,0) + 1,
                    estado = CASE WHEN LOWER(TRIM(COALESCE(estado,''))) = 'firmada' THEN estado ELSE 'codigo_enviado' END
                WHERE id = ?")
                ->execute([$id]);
            $enviados++;
            $detalle[] = ['folio' => $a['folio'] ?? '', 'nombre' => $a['usuario_nombre'] ?? '', 'correo' => $correo, 'link' => $link, 'estado' => 'Enviado'];
        } catch (Throwable $e) {
            $errores[] = ($a['folio'] ?? ('ID ' . $id)) . ': ' . $e->getMessage();
        }
    }

    if ($esCli) {
        echo "Revision de actas pendientes " . date('d-m-Y H:i:s') . PHP_EOL;
        echo "Modo: " . ($soloProbar ? 'solo probar' : 'enviar') . ($forzar ? ' / forzado' : '') . PHP_EOL;
        echo "URL base: " . $base . PHP_EOL;
        echo "Detectadas: " . count($actas) . " | Enviados: $enviados | Omitidos: $omitidos | Errores: " . count($errores) . PHP_EOL;
        foreach ($detalle as $d) echo "- {$d['estado']}: {$d['folio']} | {$d['nombre']} | {$d['correo']}" . PHP_EOL;
        foreach ($errores as $err) echo "ERROR: $err" . PHP_EOL;
        exit(count($errores) ? 1 : 0);
    }

    header('Content-Type: text/html; charset=UTF-8');
    ?>
    <!doctype html><html lang="es"><head><meta charset="utf-8"><title>Reenvío actas pendientes</title>
    <style>body{font-family:Arial,Helvetica,sans-serif;background:#eef2f7;margin:0;padding:28px;color:#111}.box{max-width:1100px;margin:0 auto;background:#fff;border-radius:16px;border-top:6px solid #ffc107;padding:24px;box-shadow:0 10px 28px rgba(0,0,0,.08)}h1{margin:0 0 8px;font-size:26px;text-transform:uppercase}.meta{font-weight:800;color:#555;margin-bottom:16px}.btn{display:inline-flex;height:38px;align-items:center;justify-content:center;border-radius:9px;padding:0 14px;background:#111;color:#ffc107;text-decoration:none;font-weight:900;margin-right:8px}.btn.y{background:#ffc107;color:#111}.ok{background:#dcfce7;border:1px solid #86efac;color:#166534;border-radius:12px;padding:12px;font-weight:900;margin:14px 0}.warn{background:#fff8dd;border:1px solid #ffc107;color:#8a5a00;border-radius:12px;padding:12px;font-weight:900;margin:14px 0}.err{background:#fee2e2;border:1px solid #fecaca;color:#991b1b;border-radius:12px;padding:12px;font-weight:900;margin:14px 0}table{width:100%;border-collapse:collapse;margin-top:18px;font-size:13px}th,td{border:1px solid #ddd;padding:9px;text-align:left;vertical-align:top}th{background:#111;color:#ffc107;text-transform:uppercase;font-size:11px}code{word-break:break-all}</style></head><body><div class="box">
    <h1>Reenvío de actas pendientes</h1>
    <div class="meta">Fecha revisión: <?= h(date('d-m-Y H:i:s')) ?> · Modo: <b><?= $soloProbar ? 'Solo probar' : 'Enviar' ?></b><?= $forzar ? ' · Forzado' : '' ?><br>URL base usada: <code><?= h($base) ?></code></div>
    <p><a class="btn" href="actas_entrega.php">Volver a actas</a><a class="btn y" href="reenviar_actas_pendientes.php?enviar=1">Enviar pendientes de hoy</a><a class="btn y" href="reenviar_actas_pendientes.php?enviar=1&forzar=1" onclick="return confirm('Esto puede reenviar correos aunque ya se haya enviado hoy. ¿Continuar?')">Forzar reenvío</a></p>
    <?php if (!empty($baseLocalNoValida ?? false)): ?><div class="err">La URL base es local. No se enviarán correos con localhost. Entra al portal desde la URL pública de Cloudflare o configura ACTAS_FIRMA_BASE_URL.</div><?php endif; ?>
    <?php if ($soloProbar): ?><div class="warn">Solo prueba: no se envió correo. Para enviar usa el botón “Enviar pendientes de hoy”.</div><?php endif; ?>
    <?php if (!$soloProbar && !$errores): ?><div class="ok">Proceso terminado. Correos enviados: <?= (int)$enviados ?>.</div><?php endif; ?>
    <?php if ($errores): ?><div class="err">Hubo errores: <?= h(implode(' | ', $errores)) ?></div><?php endif; ?>
    <?php if (!$detalle): ?><div class="warn">No hay actas pendientes con correo para reenviar.</div><?php else: ?>
    <table><thead><tr><th>Estado</th><th>Folio</th><th>Colaborador</th><th>Correo</th><th>Link</th></tr></thead><tbody>
    <?php foreach ($detalle as $d): ?><tr><td><?= h($d['estado']) ?></td><td><?= h($d['folio']) ?></td><td><?= h($d['nombre']) ?></td><td><?= h($d['correo']) ?></td><td><code><?= h($d['link']) ?></code></td></tr><?php endforeach; ?>
    </tbody></table><?php endif; ?>
    </div></body></html>
    <?php
} catch (Throwable $e) {
    if (PHP_SAPI === 'cli') {
        echo 'ERROR: ' . $e->getMessage() . PHP_EOL;
        exit(1);
    }
    header('Content-Type: text/html; charset=UTF-8');
    echo '<div style="font-family:Arial;padding:20px;background:#fee2e2;color:#991b1b;font-weight:bold;">Error: ' . h($e->getMessage()) . '</div>';
}
