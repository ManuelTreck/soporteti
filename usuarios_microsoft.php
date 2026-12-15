<?php
/*
   ACTUALIZAR USUARIOS DESDE MICROSOFT 365

   Se sube la exportación de usuarios del tenant (CSV o Excel) y se muestra qué
   cambiaría en el maestro de Usuarios: cargo, área y sucursal según RRHH, y
   quiénes ya no están. Nada se guarda hasta apretar Aplicar. La lógica está en
   usuarios_microsoft_lib.php.
*/
require 'conexion.php';
require 'auth.php';
require_once 'usuarios_microsoft_lib.php';
bloquearSiNoAdmin();

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

$mensaje = '';
$tipoMensaje = 'ok';
$revision = null;
$revisionClaves = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';

    /* Paso 1: leer el archivo y mostrar qué cambiaría. Lo leído queda en un
       archivo temporal con una clave; "Aplicar" usa esa clave. */
    if ($accion === 'revisar') {
        try {
            $arch = $_FILES['archivo'] ?? null;
            if (!is_array($arch) || (int)($arch['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$arch['tmp_name'])) {
                throw new RuntimeException('No llegó el archivo. Elígelo y vuelve a intentar.');
            }
            $ext = strtolower(pathinfo((string)$arch['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['csv', 'txt', 'xlsx'], true)) throw new RuntimeException('Tiene que ser el CSV o el Excel que exporta Microsoft.');
            $cuentas = leerTenantMs((string)$arch['tmp_name'], $ext);
            $token = bin2hex(random_bytes(12));
            file_put_contents(sys_get_temp_dir() . '/usuarios_ms_' . $token . '.json', json_encode([
                'cuentas' => $cuentas, 'archivo' => basename((string)$arch['name']), 'creado' => time(),
            ], JSON_UNESCAPED_UNICODE));
            $revision = ['token' => $token, 'archivo' => basename((string)$arch['name']), 'plan' => planMicrosoftMs($pdo, $cuentas)];
        } catch (Throwable $e) {
            $mensaje = 'No se pudo leer el archivo: ' . $e->getMessage();
            $tipoMensaje = 'bad';
        }
    }

    /* Paso 2: aplicar lo marcado. */
    if ($accion === 'aplicar') {
        try {
            $token = preg_replace('/[^a-f0-9]/', '', (string)($_POST['token'] ?? ''));
            $ruta = sys_get_temp_dir() . '/usuarios_ms_' . $token . '.json';
            $datos = ($token !== '' && is_file($ruta)) ? json_decode((string)file_get_contents($ruta), true) : null;
            if (!is_array($datos) || time() - (int)($datos['creado'] ?? 0) > 3600) {
                throw new RuntimeException('La revisión ya no está vigente. Vuelve a subir el archivo.');
            }
            $claves = array_values(array_filter(array_map('strval', (array)($_POST['claves'] ?? []))));
            if (!$claves) throw new RuntimeException('No quedó nada marcado.');
            $r = aplicarMicrosoftMs($pdo, (array)$datos['cuentas'], $claves);
            @unlink($ruta);
            $partes = [];
            if ($r['datos'])    $partes[] = $r['datos'] . ' ficha(s) con cargo, área o sucursal al día';
            if ($r['bloquear']) $partes[] = $r['bloquear'] . ' persona(s) bloqueada(s)';
            if ($r['crear'])    $partes[] = $r['crear'] . ' ficha(s) nueva(s) con RUT provisorio';
            if ($r['correo'])   $partes[] = $r['correo'] . ' correo(s) cambiado(s)';
            $mensaje = 'Usuarios actualizados desde Microsoft: ' . ($partes ? implode(' y ', $partes) : 'no hubo cambios') . '.'
                     . ($r['ya_no'] ? ' ' . $r['ya_no'] . ' ya no se aplicaron porque algo cambió entre la revisión y ahora.' : '');
        } catch (Throwable $e) {
            $mensaje = 'No se pudo aplicar: ' . $e->getMessage();
            $tipoMensaje = 'bad';
        }
    }

    /* Contraseñas de correo, paso 1: leer el Excel y mostrar a quiénes cambia.
       Las claves quedan solo en el archivo temporal, nunca en la página. */
    if ($accion === 'revisar_claves') {
        try {
            $arch = $_FILES['archivo'] ?? null;
            if (!is_array($arch) || (int)($arch['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$arch['tmp_name'])) {
                throw new RuntimeException('No llegó el archivo. Elígelo y vuelve a intentar.');
            }
            $ext = strtolower(pathinfo((string)$arch['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['csv', 'txt', 'xlsx'], true)) throw new RuntimeException('Tiene que ser Excel (.xlsx) o CSV.');
            $claves = leerClavesMs((string)$arch['tmp_name'], $ext);
            $token = bin2hex(random_bytes(12));
            file_put_contents(sys_get_temp_dir() . '/usuarios_ms_claves_' . $token . '.json', json_encode([
                'claves' => $claves, 'archivo' => basename((string)$arch['name']), 'creado' => time(),
            ], JSON_UNESCAPED_UNICODE));
            $revisionClaves = ['token' => $token, 'archivo' => basename((string)$arch['name']), 'plan' => planClavesMs($pdo, $claves)];
            $revision = false;   /* no es la revisión de cargos: se muestra la de claves */
        } catch (Throwable $e) {
            $mensaje = 'No se pudo leer el archivo: ' . $e->getMessage();
            $tipoMensaje = 'bad';
        }
    }

    /* Contraseñas de correo, paso 2: aplicar lo marcado y borrar el temporal. */
    if ($accion === 'aplicar_claves') {
        try {
            $token = preg_replace('/[^a-f0-9]/', '', (string)($_POST['token'] ?? ''));
            $ruta = sys_get_temp_dir() . '/usuarios_ms_claves_' . $token . '.json';
            $datos = ($token !== '' && is_file($ruta)) ? json_decode((string)file_get_contents($ruta), true) : null;
            if (!is_array($datos) || time() - (int)($datos['creado'] ?? 0) > 3600) {
                throw new RuntimeException('La revisión ya no está vigente. Vuelve a subir el archivo.');
            }
            $marcadas = array_values(array_filter(array_map('strval', (array)($_POST['claves'] ?? []))));
            if (!$marcadas) throw new RuntimeException('No quedó nada marcado.');
            $r = aplicarClavesMs($pdo, (array)$datos['claves'], $marcadas);
            @unlink($ruta);
            $mensaje = 'Contraseñas de correo actualizadas en ' . $r['claves'] . ' ficha(s).'
                     . ($r['ya_no'] ? ' ' . $r['ya_no'] . ' ya no se aplicaron porque algo cambió entre la revisión y ahora.' : '');
        } catch (Throwable $e) {
            $mensaje = 'No se pudo aplicar: ' . $e->getMessage();
            $tipoMensaje = 'bad';
        }
    }

    if ($revision === null) {
        header('Location: usuarios_microsoft.php?' . http_build_query(['msg' => $mensaje, 'tipo' => $tipoMensaje]));
        exit;
    }
}

if (isset($_GET['msg']) && trim((string)$_GET['msg']) !== '') {
    $mensaje = (string)$_GET['msg'];
    $tipoMensaje = ($_GET['tipo'] ?? 'ok') === 'bad' ? 'bad' : 'ok';
}

$nombresCampo = ['cargo' => 'Cargo', 'area' => 'Área', 'sucursal' => 'Sucursal'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Actualizar desde Microsoft - Soporte IT</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/estilos.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root{--yellow:#ffc107;--black:#111;--bg:#f4f5f7;--line:#e5e7eb;--green:#16a34a;--red:#dc3545;}
        *{box-sizing:border-box}
        body{margin:0;background:var(--bg);color:#111;font-family:Arial,Helvetica,sans-serif;overflow:hidden}
        .main-content{height:100vh;background:var(--bg);display:flex;flex-direction:column;overflow:hidden}
        .content{height:100vh;overflow-y:auto;overflow-x:hidden;padding:22px 28px 40px}
        .alerta{margin:0 0 16px;background:#fff;border:1px solid #d1fae5;border-left:6px solid var(--green);border-radius:8px;padding:12px 15px;font-weight:900;color:#065f46}
        .alerta.bad{border-color:#fecaca;border-left-color:var(--red);color:#991b1b}
        .caja{background:#fff;border:1px solid var(--line);border-radius:8px;overflow:hidden;margin-bottom:16px}
        .caja-cab{background:#111;color:#fff;border-top:5px solid var(--yellow);display:flex;align-items:center;justify-content:space-between;gap:14px;padding:13px 18px;flex-wrap:wrap}
        .caja-cab h2{margin:0;font-size:17px;text-transform:uppercase;font-weight:900;display:flex;gap:10px;align-items:center}
        .caja-cab h2 i{color:var(--yellow)}
        .caja-cab span{display:block;margin-top:3px;font-size:12px;color:#d1d5db;font-weight:800}
        .caja-cuerpo{padding:16px 18px;font-size:13px;line-height:1.5}
        .caja-cuerpo p{margin:0 0 10px}
        label{display:block;font-size:10px;font-weight:900;text-transform:uppercase;color:#555;margin-bottom:7px}
        .form-control{width:100%;height:42px;border:1px solid #d1d5db;border-radius:8px;padding:0 12px;font-weight:800;background:#fff;color:#111}
        input[type=file].form-control{padding:8px 12px}
        .btn{height:38px;border:0;border-radius:8px;padding:0 14px;font-weight:900;text-transform:uppercase;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:7px;font-size:11px;white-space:nowrap}
        .btn.yellow{background:var(--yellow);color:#111}.btn.gray{background:#e5e7eb;color:#111}.btn.claro{background:transparent;border:1px solid #4b5563;color:#fff}
        .btn:disabled{opacity:.45;cursor:not-allowed}
        .subir{display:grid;grid-template-columns:minmax(260px,1fr) auto;gap:10px;align-items:end;max-width:760px}
        .nota{font-size:12px;color:#5b6675;font-weight:700}
        .chips{display:flex;flex-wrap:wrap;gap:8px;margin:2px 0 4px}
        .chips span{border:1px solid var(--line);border-radius:999px;padding:5px 13px;font-size:11.5px;font-weight:800;color:#374151;background:#fafbfc}
        .chips span b{color:#111}
        .chips span.fuerte{background:#fff4d6;border-color:#f0d68a;color:#7a5a00}
        .tabla-caja{max-height:52vh;overflow:auto;border-top:1px solid var(--line)}
        table.lista{width:100%;border-collapse:collapse;font-size:12px}
        table.lista th{position:sticky;top:0;z-index:2;background:#111;color:#fff;font-size:10px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;text-align:left;padding:8px 10px;border-bottom:2px solid var(--yellow);white-space:nowrap}
        table.lista td{padding:6px 10px;border-bottom:1px solid #eef1f4;font-weight:700;vertical-align:top}
        table.lista tbody tr:nth-child(even) td{background:#fafbfc}
        table.lista tbody tr:hover td{background:#fff8e1}
        table.lista .chk{width:34px;text-align:center}
        table.lista input[type=checkbox]{width:15px;height:15px;accent-color:#ffc107;cursor:pointer}
        .antes{color:#9aa3ad;text-decoration:line-through;font-weight:700}
        .flecha{color:#c9a227;margin:0 5px}
        .ahora{color:#111;font-weight:900}
        .igual{color:#c4cad1}
        .mono{font-family:Consolas,monospace;font-size:11.5px}
        .tag{display:inline-block;margin-left:6px;font-size:9px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;border-radius:999px;padding:1px 7px;background:#f1f4f7;color:#5b6675}
        .tag.puesto{background:#fff4d6;color:#7a5a00}
        .avisos{display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:12px}
        .aviso{border:1px solid #f0d68a;background:#fffdf3;border-radius:8px;padding:10px 12px}
        .aviso h3{margin:0 0 4px;font-size:12.5px;font-weight:900;color:#7a5a00}
        .aviso p{margin:0 0 8px;font-size:11.5px;color:#5b4a12;font-weight:700}
        .aviso ul{margin:0;padding-left:16px;font-size:12px;font-weight:700;color:#333}
        .aviso li{margin:2px 0}
        .aviso li small{color:#6b7280;font-weight:700}
        .pie{position:sticky;bottom:0;display:flex;justify-content:flex-end;gap:10px;padding:12px 18px;background:#fafbfc;border-top:1px solid var(--line);margin:0 -18px -16px}
    </style>
</head>
<body>
<?php include 'sidebar.php'; ?>
<main class="main-content">
    <section class="content">
        <?php if ($mensaje !== ''): ?>
            <div class="alerta <?= h($tipoMensaje) ?>"><?= h($mensaje) ?></div>
        <?php endif; ?>

        <?php if ($revisionClaves): ?>
        <?php include __DIR__ . '/usuarios_microsoft_claves.inc.php'; ?>
        <?php elseif ($revision === null): ?>
        <?php /* ---------- Subir el archivo ---------- */ ?>
        <section class="caja">
            <div class="caja-cab">
                <div>
                    <h2><i class="fab fa-microsoft"></i> Actualizar usuarios desde Microsoft</h2>
                    <span>Cargo, área y sucursal según RRHH, y quiénes ya no están.</span>
                </div>
                <a class="btn claro" href="usuarios.php"><i class="fas fa-arrow-left"></i> Volver a Usuarios</a>
            </div>
            <div class="caja-cuerpo">
                <p>Sube la exportación de usuarios del tenant tal como sale de Microsoft
                   (<b>Centro de administración → Usuarios activos → Exportar usuarios</b>), en CSV o Excel.
                   Antes de guardar nada te muestra qué cambiaría, y puedes desmarcar lo que no quieras.</p>
                <form method="POST" enctype="multipart/form-data" class="subir">
                    <input type="hidden" name="accion" value="revisar">
                    <div>
                        <label>Archivo de Microsoft</label>
                        <input class="form-control" type="file" name="archivo" accept=".csv,.xlsx" required>
                    </div>
                    <button type="submit" class="btn yellow"><i class="fas fa-magnifying-glass"></i> Revisar cambios</button>
                </form>
                <p class="nota" style="margin-top:12px">Mejor el <b>CSV</b>: trae además las licencias y si la cuenta está bloqueada.
                   Los correos de Perú y Uruguay están en otros tenants y no se tocan.</p>
            </div>
        </section>

        <?php /* ---------- Las contraseñas de correo ---------- */ ?>
        <section class="caja">
            <div class="caja-cab">
                <div>
                    <h2><i class="fas fa-key"></i> Contraseñas de correo</h2>
                    <span>Deja la clave de cada ficha igual a la del Excel, por el correo.</span>
                </div>
            </div>
            <div class="caja-cuerpo">
                <p>Sube el Excel donde anotas las claves (columnas <b>Correo</b> y <b>PW</b>). Te muestra a quiénes se les cambia
                   la clave —sin mostrar las claves— y nada se guarda hasta que apretes Aplicar.</p>
                <form method="POST" enctype="multipart/form-data" class="subir">
                    <input type="hidden" name="accion" value="revisar_claves">
                    <div>
                        <label>Excel de claves</label>
                        <input class="form-control" type="file" name="archivo" accept=".xlsx,.csv" required>
                    </div>
                    <button type="submit" class="btn yellow"><i class="fas fa-magnifying-glass"></i> Revisar cambios</button>
                </form>
                <p class="nota" style="margin-top:12px">Si varias fichas comparten una casilla (las de Despacho), todas reciben la misma clave. Las fichas bloqueadas no se tocan.</p>
            </div>
        </section>
        <?php else: ?>
        <?php
            $plan = $revision['plan'];
            $bloquear = array_values(array_filter($plan['acciones'], fn($a) => $a['tipo'] === 'bloquear'));
            $crear = array_values(array_filter($plan['acciones'], fn($a) => $a['tipo'] === 'crear' || $a['tipo'] === 'correo'));
            $datos = array_values(array_filter($plan['acciones'], fn($a) => $a['tipo'] === 'datos'));
            $av = $plan['avisos'];
        ?>
        <form method="POST" id="formAplicar">
            <input type="hidden" name="accion" value="aplicar">
            <input type="hidden" name="token" value="<?= h($revision['token']) ?>">

            <section class="caja">
                <div class="caja-cab">
                    <div>
                        <h2><i class="fab fa-microsoft"></i> Revisa antes de actualizar</h2>
                        <span><?= h($revision['archivo']) ?> · <?= (int)$plan['cuentas'] ?> cuentas · <?= (int)$plan['con_licencia'] ?> con licencia</span>
                    </div>
                    <a class="btn claro" href="usuarios_microsoft.php"><i class="fas fa-xmark"></i> Cancelar</a>
                </div>
                <div class="caja-cuerpo">
                    <div class="chips">
                        <span class="fuerte">Cargo, área o sucursal al día <b><?= count($datos) ?></b></span>
                        <span class="fuerte">Ya no están <b><?= count($bloquear) ?></b></span>
                        <?php if ($crear): ?><span class="fuerte">Nuevos en Usuarios <b><?= count($crear) ?></b></span><?php endif; ?>
                        <span>Ya estaban bien <b><?= (int)$plan['ya_estan'] ?></b></span>
                        <?php if ($plan['otros_paises']): ?><span title="Correos .pe y .uy: están en otros tenants">Perú y Uruguay, no se tocan <b><?= (int)$plan['otros_paises'] ?></b></span><?php endif; ?>
                    </div>
                    <p class="nota">Desmarca lo que no quieras cambiar. En cada ficha se escriben solo los datos que cambian; lo demás no se toca.</p>
                    <?php if (!$plan['trae_licencias']): ?>
                        <p class="alerta bad" style="margin:10px 0 0">Este archivo no dice qué cuentas tienen licencia (es el Excel recortado): la gente nueva sale
                           <b>desmarcada</b> y pueden aparecer cuentas viejas. Para ver solo a quienes tienen licencia, sube el <b>CSV</b> original que exporta Microsoft.</p>
                    <?php endif; ?>
                </div>
            </section>

            <?php if ($crear): ?>
            <section class="caja">
                <div class="caja-cab">
                    <div>
                        <h2><i class="fas fa-user-plus"></i> Nuevos: con licencia y sin ficha</h2>
                        <span>Se crean con un RUT provisorio (99xxxxxxx-0, como el botón "Sin RUT"): cámbialo por el real en su ficha. Las casillas salen desmarcadas.</span>
                    </div>
                </div>
                <div class="tabla-caja">
                    <table class="lista">
                        <thead><tr>
                            <th class="chk"><input type="checkbox" onclick="marcarGrupo('crear', this.checked)" title="Marcar o desmarcar todos"></th>
                            <th>Nombre</th><th>Correo</th><th>Cargo</th><th>Área</th><th>Sucursal</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($crear as $a): ?>
                            <tr>
                                <td class="chk"><input type="checkbox" name="claves[]" value="<?= h($a['clave']) ?>" data-grupo="crear" <?= ($a['tipo'] === 'correo' || !empty($a['marcar'])) ? 'checked' : '' ?> onchange="contar()"></td>
                                <?php if ($a['tipo'] === 'correo'): ?>
                                    <td><?= h($a['nombre']) ?><span class="tag" title="Ya tiene ficha: solo se le cambia el correo">ya tiene ficha</span></td>
                                    <td class="mono"><span class="antes"><?= h($a['antes']) ?></span><span class="flecha">→</span><span class="ahora"><?= h($a['correo']) ?></span></td>
                                    <td colspan="3"><span class="igual">Solo cambia el correo; lo demás de su ficha queda igual.</span></td>
                                <?php else: ?>
                                    <td><?= h($a['nombre']) ?><?php if (!$a['persona']): ?><span class="tag puesto" title="Una casilla, no una persona">casilla</span><?php endif; ?></td>
                                    <td class="mono"><?= h($a['correo']) ?></td>
                                    <td><?= $a['cargo'] !== '' ? h($a['cargo']) : '<span class="igual">—</span>' ?></td>
                                    <td><?= $a['area'] !== '' ? h($a['area']) : '<span class="igual">—</span>' ?></td>
                                    <td><?= $a['sucursal'] !== '' ? h($a['sucursal']) : ($a['oficina'] !== '' ? '<span class="igual" title="No es una sucursal del sistema">' . h($a['oficina']) . ' (no se pone)</span>' : '<span class="igual">—</span>') ?></td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
            <?php endif; ?>

            <?php if ($datos): ?>
            <section class="caja">
                <div class="caja-cab">
                    <div>
                        <h2><i class="fas fa-id-badge"></i> Cargo, área y sucursal</h2>
                        <span>Según RRHH (contrato de trabajo). Lo tachado es lo que hoy dice la ficha.</span>
                    </div>
                </div>
                <div class="tabla-caja">
                    <table class="lista">
                        <thead><tr>
                            <th class="chk"><input type="checkbox" checked onclick="marcarGrupo('datos', this.checked)" title="Marcar o desmarcar todos"></th>
                            <th>Persona</th><th>Cargo</th><th>Área</th><th>Sucursal</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($datos as $a): ?>
                            <tr>
                                <td class="chk"><input type="checkbox" name="claves[]" value="<?= h($a['clave']) ?>" data-grupo="datos" checked onchange="contar()"></td>
                                <td><?= h($a['nombre']) ?><br><small class="mono" style="color:#6b7280"><?= h($a['correo']) ?></small></td>
                                <?php foreach (['cargo', 'area', 'sucursal'] as $campo): ?>
                                    <td>
                                        <?php if (isset($a['cambios'][$campo])): [$antes, $ahora] = $a['cambios'][$campo]; ?>
                                            <?php if ($antes !== ''): ?><span class="antes"><?= h($antes) ?></span><span class="flecha">→</span><?php endif; ?><span class="ahora"><?= h($ahora) ?></span>
                                        <?php else: ?><span class="igual">igual</span><?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
            <?php endif; ?>

            <?php if ($bloquear): ?>
            <section class="caja">
                <div class="caja-cab">
                    <div>
                        <h2><i class="fas fa-user-slash"></i> Ya no están: se bloquean</h2>
                        <span>Su correo ya no existe en Microsoft o la cuenta está bloqueada. Los puestos salen desmarcados: el PC sigue ahí.</span>
                    </div>
                </div>
                <div class="tabla-caja">
                    <table class="lista">
                        <thead><tr>
                            <th class="chk"><input type="checkbox" onclick="marcarGrupo('bloquear', this.checked)" title="Marcar o desmarcar todos"></th>
                            <th>Ficha</th><th>Correo</th><th>Por qué</th><th>Tiene asignado</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($bloquear as $a): ?>
                            <tr>
                                <td class="chk"><input type="checkbox" name="claves[]" value="<?= h($a['clave']) ?>" data-grupo="bloquear" <?= $a['puesto'] ? '' : 'checked' ?> onchange="contar()"></td>
                                <td><?= h($a['nombre']) ?><?php if ($a['puesto']): ?><span class="tag puesto" title="Ficha de un puesto: revisa antes de bloquearla">puesto</span><?php endif; ?></td>
                                <td class="mono"><?= h($a['correo']) ?></td>
                                <td><?= h($a['motivo']) ?></td>
                                <td><?= $a['tiene'] !== '' ? h($a['tiene']) : '<span class="igual">—</span>' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
            <?php endif; ?>

            <?php /* ---------- Lo que no se cambia solo ---------- */ ?>
            <?php if ($av['nuevos'] || $av['casillas_nuevas'] || $av['licencia_bloqueados'] || $av['compartidas'] || $av['sin_sucursal'] || $av['mismo_nombre']): ?>
            <section class="caja">
                <div class="caja-cab"><div><h2><i class="fas fa-hand"></i> Para revisar a mano</h2><span>Esto no se cambia solo.</span></div></div>
                <div class="caja-cuerpo">
                    <div class="avisos">
                        <?php if ($av['nuevos'] || $av['casillas_nuevas']): ?>
                        <div class="aviso">
                            <h3>Con licencia y sin ficha en Usuarios (<?= count($av['nuevos']) + count($av['casillas_nuevas']) ?>)</h3>
                            <p>El archivo de Microsoft no trae RUT, así que no se crean solas: créalas en Usuarios con estos datos.</p>
                            <ul>
                                <?php foreach (array_merge($av['nuevos'], $av['casillas_nuevas']) as $c): ?>
                                    <li><?= h($c['nombre']) ?> <small><?= h(implode(' · ', array_filter([$c['upn'], $c['cargo'], $c['area'], $c['oficina']]))) ?></small></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        <?php endif; ?>
                        <?php if ($av['licencia_bloqueados']): ?>
                        <div class="aviso">
                            <h3>Bloqueados acá, con licencia en Microsoft (<?= count($av['licencia_bloqueados']) ?>)</h3>
                            <p>Esas licencias se están pagando. O la ficha está mal bloqueada, o hay que quitarles la licencia en Microsoft.</p>
                            <ul>
                                <?php foreach ($av['licencia_bloqueados'] as $x): ?>
                                    <li><?= h($x['nombre']) ?> <small><?= h($x['correo'] . ' · ' . $x['licencias']) ?></small></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        <?php endif; ?>
                        <?php if ($av['compartidas']): ?>
                        <div class="aviso">
                            <h3>Varias fichas con el mismo correo (<?= count($av['compartidas']) ?>)</h3>
                            <p>No se les cambió nada: no se sabe cuál es la persona. Si una sobra, bloquéala.</p>
                            <ul>
                                <?php foreach ($av['compartidas'] as $x): ?>
                                    <li><span class="mono"><?= h($x['correo']) ?></span> <small><?= h(implode(', ', $x['fichas'])) ?></small></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        <?php endif; ?>
                        <?php if ($av['mismo_nombre']): ?>
                        <div class="aviso">
                            <h3>Cuenta nueva con el nombre de alguien que ya tiene ficha (<?= count($av['mismo_nombre']) ?>)</h3>
                            <p>No se creó otra ficha para no duplicar. Si es la misma persona con otro correo, cámbiale el correo en su ficha.</p>
                            <ul>
                                <?php foreach ($av['mismo_nombre'] as $x): ?>
                                    <li><?= h($x['nombre']) ?> <small><?= h($x['correo']) ?> · ya tiene: <?= h(implode(', ', $x['fichas'])) ?></small></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        <?php endif; ?>
                        <?php if ($av['sin_sucursal']): ?>
                        <div class="aviso">
                            <h3>Oficina que no es una sucursal del sistema (<?= count($av['sin_sucursal']) ?>)</h3>
                            <p>Su sucursal se dejó como está.</p>
                            <ul>
                                <?php foreach ($av['sin_sucursal'] as $x): ?>
                                    <li><?= h($x['nombre']) ?> <small>Microsoft dice «<?= h($x['oficina']) ?>»</small></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="pie">
                        <a class="btn gray" href="usuarios_microsoft.php">Cancelar</a>
                        <button type="submit" class="btn yellow" id="btnAplicar" onclick="return confirm('¿Aplicar los cambios marcados en Usuarios?');"><i class="fas fa-check"></i> Aplicar <span id="cuenta">0</span> cambio(s)</button>
                    </div>
                </div>
            </section>
            <?php else: ?>
                <div class="caja"><div class="caja-cuerpo"><div class="pie" style="margin:0;position:static;border:0">
                    <a class="btn gray" href="usuarios_microsoft.php">Cancelar</a>
                    <button type="submit" class="btn yellow" id="btnAplicar" onclick="return confirm('¿Aplicar los cambios marcados en Usuarios?');"><i class="fas fa-check"></i> Aplicar <span id="cuenta">0</span> cambio(s)</button>
                </div></div></div>
            <?php endif; ?>
        </form>
        <?php endif; ?>
    </section>
</main>
<script>
/* Marcar o desmarcar una tabla entera, y contar lo marcado en el botón. */
function marcarGrupo(grupo, si){
    document.querySelectorAll('input[name="claves[]"][data-grupo="' + grupo + '"]').forEach(c => { c.checked = si; });
    contar();
}
function contar(){
    const n = document.querySelectorAll('input[name="claves[]"]:checked').length;
    const c = document.getElementById('cuenta');
    if (c) c.textContent = n;
    const b = document.getElementById('btnAplicar');
    if (b) b.disabled = n === 0;
}
contar();
</script>
</body>
</html>
