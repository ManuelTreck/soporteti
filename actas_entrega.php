<?php
require 'conexion.php';
require 'auth.php';

if (file_exists(__DIR__ . '/public_api_config.php')) {
    require __DIR__ . '/public_api_config.php';
}

date_default_timezone_set('America/Santiago');

try {
    // Chile continental en horario de invierno: UTC-04:00.
    // Corrige CURRENT_TIMESTAMP en regeneracion de links y la hora mostrada en el portal.
    $pdo->exec("SET time_zone = '-04:00'");
} catch (Throwable $e) {
    // Si MySQL no permite cambiar la zona horaria, el sistema sigue funcionando.
}

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function fechaActa($fecha, $conHora = false): string {
    $fecha = trim((string)($fecha ?? ''));
    if ($fecha === '' || $fecha === '0000-00-00' || strtoupper($fecha) === 'NULL') return 'N/A';
    $ts = strtotime($fecha);
    if (!$ts) return $fecha;
    return date($conHora ? 'd-m-Y H:i' : 'd-m-Y', $ts);
}

function estadoActaTexto($estado): string {
    $estado = strtolower(trim((string)$estado));
    return match ($estado) {
        'firmada' => 'Firmada',
        'codigo_enviado' => 'Código enviado',
        'pendiente' => 'Pendiente',
        default => $estado !== '' ? ucfirst($estado) : 'Pendiente',
    };
}

function estadoActaClase($estado): string {
    $estado = strtolower(trim((string)$estado));
    return match ($estado) {
        'firmada' => 'ok',
        'codigo_enviado' => 'warn',
        default => 'gray',
    };
}

function urlBaseSoporte(): string {
    $host = trim((string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $scriptDir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/soporte/actas_entrega.php')));
    $scriptDir = rtrim($scriptDir, '/');
    if ($scriptDir === '' || $scriptDir === '.' || $scriptDir === '/') {
        $scriptDir = '/soporte';
    }

    $forwardedProto = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
    $esHttps = (
        (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') ||
        $forwardedProto === 'https' ||
        stripos($host, 'trycloudflare.com') !== false
    );

    $baseUrl = ($esHttps ? 'https' : 'http') . '://' . $host . $scriptDir;

    // Guarda la última URL pública usada (Cloudflare / dominio), para que tareas programadas por CLI puedan enviar links correctos.
    try {
        $hostPlano = preg_replace('/:\d+$/', '', $host);
        $esLocal = in_array(strtolower($hostPlano), ['localhost', '127.0.0.1', '::1'], true)
            || preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2[0-9]|3[0-1])\.)/', $hostPlano);
        if (!$esLocal) {
            $dirData = __DIR__ . '/data';
            if (!is_dir($dirData)) @mkdir($dirData, 0777, true);
            @file_put_contents($dirData . '/url_publica_soporte.txt', $baseUrl);
        }
    } catch (Throwable $e) {}

    return $baseUrl;
}

function asegurarTablaActasEntrega(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS actas_entrega (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $alteraciones = [
        "ALTER TABLE actas_entrega ADD COLUMN token_public VARCHAR(160) DEFAULT NULL AFTER token_hash",
        "ALTER TABLE actas_entrega ADD COLUMN usuario_celular VARCHAR(50) DEFAULT NULL AFTER usuario_correo",
        "ALTER TABLE actas_entrega ADD COLUMN acepto_firma_en DATETIME DEFAULT NULL AFTER codigo_validacion",
        "ALTER TABLE actas_entrega ADD COLUMN ultimo_recordatorio_en DATETIME DEFAULT NULL AFTER acepto_firma_en",
        "ALTER TABLE actas_entrega ADD COLUMN recordatorios_enviados INT NOT NULL DEFAULT 0 AFTER ultimo_recordatorio_en"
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

function linkFirmaActa($tokenPublic): string {
    $tokenPublic = trim((string)($tokenPublic ?? ''));
    if ($tokenPublic === '') return '';

    if (defined('FIRMAS_PUBLIC_BASE_URL') && trim((string)FIRMAS_PUBLIC_BASE_URL) !== '') {
        return rtrim((string)FIRMAS_PUBLIC_BASE_URL, '/') . '/firma.php?token=' . urlencode($tokenPublic);
    }

    return urlBaseSoporte() . '/firmar_acta.php?token=' . urlencode($tokenPublic);
}

function apiFirmasPublicasConfigurada(): bool {
    return defined('FIRMAS_PUBLIC_API_BASE')
        && defined('FIRMAS_PUBLIC_API_KEY')
        && trim((string)FIRMAS_PUBLIC_API_BASE) !== ''
        && trim((string)FIRMAS_PUBLIC_API_KEY) !== ''
        && trim((string)FIRMAS_PUBLIC_API_KEY) !== 'CAMBIAR_POR_LA_MISMA_CLAVE_DEL_HOSTING';
}

try {
    asegurarTablaActasEntrega($pdo);
} catch (Throwable $e) {
    die('Error preparando portal de actas: ' . h($e->getMessage()));
}

/* =========================================================
   ELIMINAR ACTAS SELECCIONADAS
   ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['eliminar_actas'])) {
    $idsEliminar = $_POST['actas_ids'] ?? [];
    if (!is_array($idsEliminar)) {
        $idsEliminar = [];
    }

    $idsEliminar = array_values(array_unique(array_filter(array_map('intval', $idsEliminar), fn($id) => $id > 0)));

    if (!$idsEliminar) {
        header('Location: actas_entrega.php?sin_seleccion=1');
        exit;
    }

    try {
        $placeholders = implode(',', array_fill(0, count($idsEliminar), '?'));
        $stmtFirmadas = $pdo->prepare("SELECT COUNT(*) FROM actas_entrega WHERE id IN ($placeholders) AND LOWER(TRIM(COALESCE(estado,''))) = 'firmada'");
        $stmtFirmadas->execute($idsEliminar);
        $firmadasProtegidas = (int)$stmtFirmadas->fetchColumn();

        $stmtEliminar = $pdo->prepare("DELETE FROM actas_entrega WHERE id IN ($placeholders) AND LOWER(TRIM(COALESCE(estado,''))) <> 'firmada'");
        $stmtEliminar->execute($idsEliminar);
        $query = 'eliminadas=' . (int)$stmtEliminar->rowCount();
        if ($firmadasProtegidas > 0) {
            $query .= '&firmadas_protegidas=' . $firmadasProtegidas;
        }
        header('Location: actas_entrega.php?' . $query);
        exit;
    } catch (Throwable $e) {
        header('Location: actas_entrega.php?error_eliminar=1');
        exit;
    }
}

/* =========================================================
   REGENERAR LINK PARA ACTA PENDIENTE
   ========================================================= */
if (isset($_GET['generar_link'])) {
    $id = (int)($_GET['generar_link'] ?? 0);
    if ($id > 0) {
        $stmt = $pdo->prepare("SELECT id, estado FROM actas_entrega WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $actaTmp = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($actaTmp && strtolower((string)$actaTmp['estado']) !== 'firmada') {
            $token = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $token);
            $upd = $pdo->prepare("UPDATE actas_entrega SET token_public = ?, token_hash = ?, estado = 'pendiente' WHERE id = ?");
            $upd->execute([$token, $tokenHash, $id]);
        }
    }

    header('Location: actas_entrega.php');
    exit;
}

/* =========================================================
   VISTA / IMPRESIÓN DE ACTA
   ========================================================= */
if (isset($_GET['ver'])) {
    $id = (int)($_GET['ver'] ?? 0);

    $stmt = $pdo->prepare("SELECT * FROM actas_entrega WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $acta = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$acta) {
        die('Acta no encontrada.');
    }

    $fechaEntregaTexto = fechaActa($acta['fecha_entrega'] ?? '');
    $modeloTexto = trim((string)($acta['tipo_equipo'] ?? '') . ' ' . (string)($acta['modelo'] ?? ''));
    if ($modeloTexto === '') $modeloTexto = 'Equipo';
    $accesorios = trim((string)($acta['accesorios'] ?? ''));
    if ($accesorios === '') $accesorios = 'Cargador PC';
    $firmada = strtolower((string)($acta['estado'] ?? '')) === 'firmada';

    header('Content-Type: text/html; charset=UTF-8');
    ?>
    <!DOCTYPE html>
    <html lang="es">
    <head>
        <meta charset="UTF-8">
        <title><?= h($acta['folio'] ?? 'Acta') ?></title>
        <style>
            @page{size:A4;margin:0;}
            *{box-sizing:border-box;}
            body{font-family:Arial,Helvetica,sans-serif;margin:0;background:#eef2f7;color:#111;padding:22px;}
            .top-actions{width:816px;margin:0 auto 14px;display:flex;gap:10px;justify-content:flex-end;align-items:center;}
            .btn{height:38px;border:0;border-radius:9px;padding:0 14px;font-weight:900;text-transform:uppercase;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;}
            .btn.yellow{background:#ffc107;color:#111;}
            .btn.dark{background:#111;color:#fff;}
            .btn.gray{background:#e9edf3;color:#111;}
            .acta{width:816px;min-height:1056px;margin:0 auto;background:#fff;border:1px solid #e5e7eb;padding:38px 52px 34px;display:flex;flex-direction:column;box-shadow:0 10px 28px rgba(0,0,0,.08);}
            .doc-meta{text-align:right;font-size:10px;color:#333;font-weight:900;line-height:1.35;margin-bottom:24px;}
            .title{margin:12px auto 28px;text-align:center;border:1.4px solid #111;font-weight:900;font-size:12px;text-transform:uppercase;padding:6px 10px;width:430px;max-width:100%;}
            .intro{font-size:11.5px;text-align:justify;line-height:1.62;margin:0 0 22px;}
            .section-title{font-weight:900;margin:0 0 10px;font-size:11.5px;}
            .bullets{font-size:11.5px;line-height:1.55;margin:0 0 22px 18px;padding:0;}
            .bullets li{margin:7px 0;}
            .note{font-size:11.5px;text-align:justify;line-height:1.58;margin:0 0 20px;}
            .firma-simple{display:grid;grid-template-columns:1fr 1fr;gap:72px;margin-top:auto;padding-top:70px;align-items:end;}
            .firma-box{min-height:118px;font-size:10px;color:#111;}
            .firma-info{min-height:42px;line-height:1.45;margin-bottom:34px;}
            .firma-line{border-top:1.4px solid #111;width:230px;margin:0 auto 7px;}
            .firma-name{text-align:center;font-weight:900;text-transform:uppercase;font-size:10px;}
            .firma-role{text-align:center;font-size:8.2px;color:#333;font-weight:900;text-transform:uppercase;margin-top:3px;}
            .firma-date{text-align:center;font-size:9px;color:#555;margin-top:11px;}
            .signed-box{border:1.6px solid #16a34a;border-radius:10px;background:#f0fdf4;padding:10px 12px;margin-top:24px;font-size:10.5px;line-height:1.45;}
            .signed-box b{color:#065f46;}
            .pending-box{border:1.6px solid #f59e0b;border-radius:10px;background:#fff8dd;padding:10px 12px;margin-top:24px;font-size:10.5px;line-height:1.45;}
            @media print{
                body{background:#fff;padding:0;}
                .top-actions{display:none;}
                .acta{box-shadow:none;border:0;width:100%;min-height:100vh;margin:0;padding:38px 52px 34px;}
                .signed-box,.pending-box{-webkit-print-color-adjust:exact;print-color-adjust:exact;}
            }
        </style>
    </head>
    <body>
        <div class="top-actions">
            <a class="btn gray" href="actas_entrega.php">Volver al portal</a>
            <button class="btn yellow" onclick="window.print()">Descargar / imprimir</button>
        </div>

        <main class="acta">
            <div class="doc-meta">
                Folio: <?= h($acta['folio'] ?? '') ?><br>
                Fecha: <?= h($fechaEntregaTexto) ?><br>
                Estado: <?= h(estadoActaTexto($acta['estado'] ?? 'pendiente')) ?>
            </div>

            <div class="title">ACTA DE ENTREGA DE EQUIPO</div>

            <p class="intro">
                Mediante el presente documento, <b>Treck S.A.</b>, con domicilio en <b>Santa Rosa N° 5220</b>,
                comuna de <b>San Joaquín</b>, ciudad de <b>Santiago</b>, a través del área de <b>Soporte TI</b>,
                hace entrega al colaborador <b><?= h($acta['usuario_nombre'] ?? '________________') ?></b>,
                perteneciente a la sucursal <b><?= h($acta['sucursal'] ?? '________________') ?></b>,
                de un equipo computacional para el desarrollo de sus funciones laborales, quien declara recibirlo en conformidad.
            </p>

            <div class="section-title">Características del equipo:</div>
            <ul class="bullets">
                <li>1 unidad de <b><?= h(mb_strtoupper($modeloTexto, 'UTF-8')) ?></b>.</li>
                <?php if (trim((string)($acta['numero_serie'] ?? '')) !== ''): ?>
                    <li><b>Número de serie:</b> <?= h($acta['numero_serie'] ?? '') ?></li>
                <?php endif; ?>
                <li><b>Accesorios entregados:</b> <?= h($accesorios) ?>.</li>
            </ul>

            <p class="note">
                Se deja constancia de que el equipo y sus accesorios son entregados bajo cuidado y custodia del colaborador,
                comprometiéndose a utilizarlos correctamente para fines laborales, mantenerlos en buen estado y no instalar software no autorizado por la empresa.
            </p>

            <p class="note">
                Asimismo, el colaborador se compromete a devolver el equipo y los accesorios en condiciones adecuadas cuando sean requeridos por la empresa o al término de su relación laboral.
            </p>

            <?php if (trim((string)($acta['observaciones'] ?? '')) !== ''): ?>
                <p class="note"><b>Observaciones:</b> <?= nl2br(h($acta['observaciones'] ?? '')) ?></p>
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
                        <b><?= h($acta['usuario_nombre'] ?? '________________') ?></b><br>
                        Sucursal: <?= h($acta['sucursal'] ?? '________________') ?>
                    </div>
                    <div class="firma-line"></div>
                    <div class="firma-name"><?= h($acta['usuario_nombre'] ?? '________________') ?></div>
                    <div class="firma-role">Colaborador que recibe</div>
                    <div class="firma-date">Fecha: <?= h($fechaEntregaTexto) ?></div>
                </div>
            </div>

            <?php if ($firmada): ?>
                <div class="signed-box">
                    <b>Documento firmado electrónicamente</b><br>
                    Firmado por: <?= h($acta['usuario_nombre'] ?? '') ?><br>
                    Fecha y hora de firma: <?= h(fechaActa($acta['firmado_en'] ?? '', true)) ?><br>
                    Método de validación: Código de verificación<br>
                    Código de validación: <?= h($acta['codigo_validacion'] ?? '') ?><br>
                    Correo validado: <?= h($acta['usuario_correo'] ?? 'N/A') ?><br>
                    IP de firma: <?= h($acta['ip_firma'] ?? '') ?><br>
                    Hash del documento: <?= h($acta['hash_documento'] ?? '') ?>
                </div>
            <?php else: ?>
                <div class="pending-box">
                    <b>Acta pendiente de firma</b><br>
                    Esta acta aún no ha sido aprobada electrónicamente por el colaborador.
                </div>
            <?php endif; ?>
        </main>
    </body>
    </html>
    <?php
    exit;
}

/* =========================================================
   LISTADO
   ========================================================= */
$q = trim((string)($_GET['q'] ?? ''));
$estado = trim((string)($_GET['estado'] ?? ''));
$desde = trim((string)($_GET['desde'] ?? ''));
$hasta = trim((string)($_GET['hasta'] ?? ''));

$where = [];
$params = [];

if ($q !== '') {
    $where[] = "(folio LIKE ? OR usuario_nombre LIKE ? OR sucursal LIKE ? OR modelo LIKE ? OR numero_serie LIKE ? OR usuario_correo LIKE ?)";
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like, $like, $like);
}

if ($estado !== '') {
    $where[] = "estado = ?";
    $params[] = $estado;
}

if ($desde !== '') {
    $where[] = "DATE(creado_en) >= ?";
    $params[] = $desde;
}

if ($hasta !== '') {
    $where[] = "DATE(creado_en) <= ?";
    $params[] = $hasta;
}

$sqlWhere = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$stmt = $pdo->prepare("SELECT * FROM actas_entrega $sqlWhere ORDER BY creado_en DESC, id DESC LIMIT 500");
$stmt->execute($params);
$actas = $stmt->fetchAll(PDO::FETCH_ASSOC);

$stats = [
    'total' => 0,
    'pendiente' => 0,
    'codigo_enviado' => 0,
    'firmada' => 0
];

try {
    $rowsStats = $pdo->query("SELECT estado, COUNT(*) total FROM actas_entrega GROUP BY estado")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rowsStats as $r) {
        $k = strtolower(trim((string)$r['estado']));
        $stats[$k] = (int)$r['total'];
        $stats['total'] += (int)$r['total'];
    }
} catch (Throwable $e) {}

header('Content-Type: text/html; charset=UTF-8');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Actas de entrega - Soporte TI</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/estilos.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

    <style>
        :root{--yellow:#ffc107;--black:#111;--bg:#eef2f7;--muted:#555;}
        *{box-sizing:border-box;}
        body{margin:0;background:var(--bg);font-family:Arial,Helvetica,sans-serif;color:#111;}
        .main-content{margin-left:240px;min-height:100vh;background:var(--bg);}
        .topbar{height:62px;background:#fff;border-bottom:1px solid #ddd;display:flex;align-items:center;justify-content:space-between;padding:0 24px;}
        .topbar h1{margin:0;font-size:18px;font-weight:900;line-height:1.05;}
        .topbar p{margin:3px 0 0;font-size:11px;color:#555;font-weight:700;}
        .top-actions{display:flex;gap:10px;align-items:center;}
        .btn{height:36px;border:0;border-radius:9px;padding:0 13px;font-weight:900;text-transform:uppercase;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:6px;cursor:pointer;font-size:11px;}
        .btn.yellow{background:var(--yellow);color:#111;}
        .btn.dark{background:#111;color:#fff;}
        .btn.gray{background:#e9edf3;color:#111;}
        .btn.green{background:#16a34a;color:#fff;}
        .btn.red{background:#dc2626;color:#fff;}
        .btn.tiny{height:24px;border-radius:7px;padding:0 8px;font-size:8px;}
        .page{padding:12px 18px 18px;}
        .cards{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px;margin-bottom:8px;}
        .card{background:#fff;border:1px solid #e5e7eb;border-left:3px solid var(--yellow);border-radius:9px;padding:7px 10px;box-shadow:0 4px 10px rgba(0,0,0,.03);min-height:44px;display:flex;flex-direction:column;justify-content:center;}
        .card b{display:block;font-size:16px;font-weight:900;line-height:1;}
        .card span{display:block;margin-top:4px;font-size:8px;color:#555;font-weight:900;text-transform:uppercase;}
        .panel{background:#fff;border-radius:10px;border-top:4px solid #111;box-shadow:0 6px 14px rgba(0,0,0,.045);padding:9px 10px 10px;}
        .filters{display:grid;grid-template-columns:1fr 170px 135px 135px auto auto;gap:8px;margin-bottom:10px;align-items:center;}
        .filters input,.filters select{height:36px;border:1px solid #d1d5db;border-radius:9px;padding:0 11px;font-size:11px;font-weight:800;outline:none;}
        .filters input:focus,.filters select:focus{border-color:var(--yellow);box-shadow:0 0 0 3px rgba(255,193,7,.14);}
        .panel-tools{display:flex;justify-content:flex-end;align-items:center;gap:6px;margin:-3px 0 7px;}
        .delete-tools{display:none;align-items:center;gap:6px;}
        body.delete-mode .delete-tools{display:flex;}
        body.delete-mode #btnModoEliminar{display:none;}
        .select-col{display:none;width:28px;text-align:center;}
        body.delete-mode .select-col{display:table-cell;}
        .select-col input{width:13px;height:13px;cursor:pointer;}
        .lock-signed{display:inline-flex;align-items:center;justify-content:center;width:20px;height:20px;border-radius:999px;background:#dcfce7;color:#166534;border:1px solid #86efac;font-size:10px;font-weight:900;}
        .portal-msg{border-radius:9px;padding:8px 10px;margin:0 0 9px;font-size:11px;font-weight:900;}
        .portal-msg.ok{background:#dcfce7;color:#166534;border:1px solid #86efac;}
        .portal-msg.warn{background:#fff8dd;color:#8a5a00;border:1px solid #ffc107;}
        .portal-msg.err{background:#fee2e2;color:#991b1b;border:1px solid #fecaca;}
        .table-wrap{max-height:calc(100vh - 245px);overflow-y:auto;overflow-x:hidden;padding-right:4px;}
        .table-wrap thead th{position:sticky;top:0;background:#fff;z-index:5;}
        table{width:100%;border-collapse:separate;border-spacing:0 4px;font-size:10px;table-layout:fixed;}
        th{text-align:left;color:#555;font-size:8.8px;text-transform:uppercase;padding:4px 6px;border-bottom:1.5px solid #111;}
        td{background:#fff;border-top:1px solid #111;border-bottom:1px solid #111;padding:5px 6px;vertical-align:middle;line-height:1.14;}
        td:first-child{border-left:1px solid #111;border-radius:6px 0 0 6px;}
        body:not(.delete-mode) td:nth-child(2){border-left:1px solid #111;border-radius:6px 0 0 6px;}
        td:last-child{border-right:1px solid #111;border-radius:0 6px 6px 0;}
        .strong{font-weight:900;font-size:10.2px;}
        .muted{font-size:8.8px;color:#555;font-weight:700;}
        .mono{font-family:Consolas,monospace;font-weight:900;font-size:9.4px;}
        .pill{display:inline-flex;align-items:center;justify-content:center;height:19px;border-radius:999px;padding:0 7px;font-size:8px;font-weight:900;text-transform:uppercase;}
        .pill.ok{background:#dcfce7;color:#166534;border:1px solid #86efac;}
        .pill.warn{background:#fff8dd;color:#8a5a00;border:1px solid #ffc107;}
        .pill.gray{background:#e9edf3;color:#333;border:1px solid #d1d5db;}
        .actions{display:flex;gap:3px;flex-wrap:wrap;}
        .actions .btn{height:24px;border-radius:6px;padding:0 7px;font-size:8.5px;}
        .empty{padding:26px;text-align:center;border:1px dashed #bbb;border-radius:14px;background:#fafafa;color:#555;font-weight:900;}
        @media(max-width:1100px){
            .main-content{margin-left:0;}
            .cards{grid-template-columns:repeat(2,minmax(0,1fr));}
            .filters{grid-template-columns:1fr;}
            .panel{overflow-x:auto;}
            .table-wrap{max-height:650px;overflow:auto;}
            table{min-width:680px;}
        }
        @media(max-width:720px){
            .cards{grid-template-columns:1fr;}
            .topbar{height:auto;align-items:flex-start;flex-direction:column;padding:18px;}
            .page{padding:18px;}
        }
    </style>
</head>
<body>
<?php include 'sidebar.php'; ?>

<div class="main-content">
    <div class="topbar">
        <div>
            <h1>Portal de actas de entrega</h1>
            <p>Control de actas enviadas, pendientes y firmadas electrónicamente.</p>
        </div>
        <div class="top-actions">
            <a class="btn yellow" href="equipos.php?abrir_acta=1"><i class="fas fa-file-signature"></i> Nueva acta</a>
            <?php if (apiFirmasPublicasConfigurada()): ?>
                <a class="btn green" href="sincronizar_firmas_publicas.php">Sincronizar firmas</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="page">
        <div class="cards">
            <div class="card"><b><?= (int)$stats['total'] ?></b><span>Total actas</span></div>
            <div class="card"><b><?= (int)($stats['pendiente'] ?? 0) ?></b><span>Pendientes</span></div>
            <div class="card"><b><?= (int)($stats['codigo_enviado'] ?? 0) ?></b><span>Código enviado</span></div>
            <div class="card"><b><?= (int)($stats['firmada'] ?? 0) ?></b><span>Firmadas</span></div>
        </div>

        <div class="panel">
            <form class="filters" method="GET">
                <input type="text" name="q" placeholder="Buscar por folio, colaborador, sucursal, equipo, serie o correo..." value="<?= h($q) ?>">
                <select name="estado">
                    <option value="">Todos los estados</option>
                    <option value="pendiente" <?= $estado === 'pendiente' ? 'selected' : '' ?>>Pendiente</option>
                    <option value="codigo_enviado" <?= $estado === 'codigo_enviado' ? 'selected' : '' ?>>Código enviado</option>
                    <option value="firmada" <?= $estado === 'firmada' ? 'selected' : '' ?>>Firmada</option>
                </select>
                <input type="date" name="desde" value="<?= h($desde) ?>">
                <input type="date" name="hasta" value="<?= h($hasta) ?>">
                <button class="btn dark" type="submit">Filtrar</button>
                <a class="btn gray" href="actas_entrega.php">Restablecer vista</a>
            </form>

            <?php if (isset($_GET['eliminadas'])): ?>
                <div class="portal-msg ok">Actas eliminadas: <?= (int)$_GET['eliminadas'] ?>.</div>
                <?php if (!empty($_GET['firmadas_protegidas'])): ?>
                    <div class="portal-msg warn">Actas firmadas protegidas: <?= (int)$_GET['firmadas_protegidas'] ?>. No se eliminaron porque son respaldo de firma.</div>
                <?php endif; ?>
            <?php elseif (isset($_GET['sync_ok'])): ?>
                <div class="portal-msg ok">
                    SincronizaciÃ³n completada. Firmas recibidas: <?= (int)($_GET['sync_recibidas'] ?? 0) ?>.
                    Actas actualizadas en este listado: <?= (int)($_GET['sync_actualizadas'] ?? 0) ?>.
                    Omitidas: <?= (int)($_GET['sync_omitidas'] ?? 0) ?>.
                </div>
            <?php elseif (isset($_GET['sync_error'])): ?>
                <div class="portal-msg err">No se pudo sincronizar: <?= h($_GET['sync_error']) ?></div>
            <?php elseif (isset($_GET['sin_seleccion'])): ?>
                <div class="portal-msg warn">No seleccionaste ninguna acta para eliminar.</div>
            <?php elseif (isset($_GET['error_eliminar'])): ?>
                <div class="portal-msg err">No se pudieron eliminar las actas seleccionadas.</div>
            <?php endif; ?>

            <?php if (!$actas): ?>
                <div class="empty">No hay actas para mostrar.</div>
            <?php else: ?>
                <form method="POST" id="formEliminarActas" onsubmit="return confirmarEliminarActas();">
                <div class="panel-tools">
                    <button class="btn red tiny" type="button" id="btnModoEliminar" onclick="activarModoEliminar()">Eliminar pruebas</button>
                    <div class="delete-tools">
                        <button class="btn red tiny" type="submit" name="eliminar_actas" value="1">Eliminar seleccionadas</button>
                        <button class="btn gray tiny" type="button" onclick="cancelarModoEliminar()">Cancelar</button>
                    </div>
                </div>
                <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th class="select-col"><input type="checkbox" id="chkTodasActas" onclick="marcarTodasActas(this)"></th>
                            <th style="width:125px;">Folio</th>
                            <th style="width:180px;">Colaborador</th>
                            <th style="width:120px;">Sucursal</th>
                            <th style="width:90px;">Estado</th>
                            <th style="width:120px;">Fecha</th>
                            <th style="width:135px;">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($actas as $a): 
                        $link = linkFirmaActa($a['token_public'] ?? '');
                        $estadoFila = strtolower(trim((string)($a['estado'] ?? 'pendiente')));
                    ?>
                        <tr>
                            <td class="select-col">
                                <?php if ($estadoFila === 'firmada'): ?>
                                    <span class="lock-signed" title="Acta firmada protegida"><i class="fas fa-lock"></i></span>
                                <?php else: ?>
                                    <input type="checkbox" name="actas_ids[]" value="<?= (int)$a['id'] ?>">
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="mono"><?= h($a['folio'] ?? '') ?></div>
                                <div class="muted">C: <?= h(fechaActa($a['creado_en'] ?? '', true)) ?></div>
                            </td>
                            <td>
                                <div class="strong"><?= h($a['usuario_nombre'] ?? 'N/A') ?></div>
                                <div class="muted"><?= h($a['usuario_correo'] ?? '') ?></div>
                            </td>
                            <td class="strong"><?= h($a['sucursal'] ?? 'N/A') ?></td>
                            <td><span class="pill <?= h(estadoActaClase($estadoFila)) ?>"><?= h(estadoActaTexto($estadoFila)) ?></span></td>
                            <td class="muted">
                                <?php if (!empty($a['firmado_en'])): ?>
                                    <?= h(fechaActa($a['firmado_en'] ?? '', true)) ?>
                                <?php else: ?>
                                    <?= h(fechaActa($a['creado_en'] ?? '', true)) ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="actions">
                                    <a class="btn dark" href="actas_entrega.php?ver=<?= (int)$a['id'] ?>" target="_blank">Ver</a>

                                    <?php if ($estadoFila !== 'firmada'): ?>
                                        <?php if (apiFirmasPublicasConfigurada()): ?>
                                            <a class="btn green" href="subir_acta_publica.php?id=<?= (int)$a['id'] ?>">Publicar</a>
                                        <?php endif; ?>
                                        <?php if ($link !== ''): ?>
                                            <button class="btn yellow" type="button" onclick="copiarTexto('<?= h($link) ?>')">Copiar</button>
                                        <?php else: ?>
                                            <a class="btn yellow" href="actas_entrega.php?generar_link=<?= (int)$a['id'] ?>" onclick="return confirm('Se generará un nuevo link y se invalidará el anterior si existía. ¿Continuar?')">Generar</a>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <button class="btn green" type="button" onclick="window.open('actas_entrega.php?ver=<?= (int)$a['id'] ?>','_blank')">Firmada</button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
function copiarTexto(texto){
    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(texto).then(function(){ alert('Link copiado.'); });
    } else {
        const t = document.createElement('textarea');
        t.value = texto;
        t.style.position = 'fixed';
        t.style.left = '-9999px';
        document.body.appendChild(t);
        t.focus();
        t.select();
        document.execCommand('copy');
        document.body.removeChild(t);
        alert('Link copiado.');
    }
}

function activarModoEliminar(){
    document.body.classList.add('delete-mode');
}

function cancelarModoEliminar(){
    document.body.classList.remove('delete-mode');
    const master = document.getElementById('chkTodasActas');
    if (master) master.checked = false;
    document.querySelectorAll('input[name="actas_ids[]"]').forEach(function(chk){
        chk.checked = false;
    });
}

function marcarTodasActas(master){
    document.querySelectorAll('input[name="actas_ids[]"]').forEach(function(chk){
        chk.checked = master.checked;
    });
}

function confirmarEliminarActas(){
    const seleccionadas = document.querySelectorAll('input[name="actas_ids[]"]:checked').length;
    if (!seleccionadas) {
        alert('Selecciona al menos una acta para eliminar.');
        return false;
    }
    return confirm('Se eliminarán ' + seleccionadas + ' acta(s) no firmada(s). Las actas firmadas quedan protegidas. ¿Continuar?');
}
</script>
</body>
</html>
