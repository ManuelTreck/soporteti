<?php
require 'conexion.php';
require 'auth.php';
require_once 'papelera_lib.php';

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

asegurarPapelera($pdo);
/* Cada visita limpia lo que ya cumplió los 30 días. */
$purgados = purgarPapelera($pdo);

$puedeEditar = function_exists('esAdmin') ? esAdmin() : false;
$mensaje = '';
$tipoMensaje = 'ok';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (function_exists('bloquearSiNoAdmin')) bloquearSiNoAdmin();
    $accion = $_POST['accion'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    if ($accion === 'recuperar' && $id > 0) {
        $r = restaurarDePapelera($pdo, $id);
        header('Location: papelera.php?' . ($r['ok'] ? 'ok=' : 'error=') . rawurlencode($r['mensaje']));
        exit;
    }
    if ($accion === 'borrar' && $id > 0) {
        $pdo->prepare("DELETE FROM papelera WHERE id = ?")->execute([$id]);
        header('Location: papelera.php?ok=' . rawurlencode('Eliminado definitivamente.'));
        exit;
    }
    if ($accion === 'vaciar') {
        $n = (int)$pdo->query("SELECT COUNT(*) FROM papelera")->fetchColumn();
        $pdo->exec("DELETE FROM papelera");
        header('Location: papelera.php?ok=' . rawurlencode("Papelera vaciada: $n elemento(s)."));
        exit;
    }
}

if (isset($_GET['ok'])) { $mensaje = (string)$_GET['ok']; $tipoMensaje = 'ok'; }
if (isset($_GET['error'])) { $mensaje = (string)$_GET['error']; $tipoMensaje = 'bad'; }

$moduloFiltro = trim((string)($_GET['modulo'] ?? ''));
$sql = "SELECT * FROM papelera";
$params = [];
if ($moduloFiltro !== '') { $sql .= " WHERE modulo = ?"; $params[] = $moduloFiltro; }
$sql .= " ORDER BY borrado_en DESC, id DESC";
$st = $pdo->prepare($sql);
$st->execute($params);
$items = $st->fetchAll(PDO::FETCH_ASSOC);

$porModulo = [];
foreach ($pdo->query("SELECT modulo, COUNT(*) n FROM papelera GROUP BY modulo ORDER BY modulo") as $r) {
    $porModulo[$r['modulo']] = (int)$r['n'];
}
$totalPapelera = array_sum($porModulo);

$etiquetasModulo = [
    'impresoras' => ['Impresoras', 'fa-print'],
    'camaras' => ['Cámaras', 'fa-video'],
    'equipos' => ['Equipos / PC', 'fa-desktop'],
    'redes' => ['Red', 'fa-network-wired'],
    'starlink' => ['Starlink', 'fa-satellite-dish'],
    'licencias_ms' => ['Licencias Microsoft', 'fa-id-badge'],
    'reparto' => ['Secciones de reparto', 'fa-file-invoice-dollar'],
    'gestion_compras' => ['Gestión de compras', 'fa-clipboard-list'],
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Papelera - Soporte IT</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/estilos.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root{--yellow:#ffc107;--line:#e5e7eb;--green:#16a34a;--red:#dc3545}
        *{box-sizing:border-box}
        body{margin:0;background:#f4f5f7;color:#111;font-family:Arial,Helvetica,sans-serif}
        .main-content{min-height:100vh}
        .content{padding:24px 32px 42px}
        .alerta{margin:0 0 16px;background:#fff;border:1px solid #d1fae5;border-left:6px solid var(--green);border-radius:8px;padding:12px 15px;font-weight:900;color:#065f46}
        .alerta.bad{border-color:#fecaca;border-left-color:var(--red);color:#991b1b}
        .caja{background:#fff;border:1px solid var(--line);border-radius:8px;overflow:hidden;box-shadow:0 6px 18px rgba(0,0,0,.04)}
        .caja-head{min-height:62px;background:#111;color:#fff;border-top:5px solid var(--yellow);display:flex;align-items:center;justify-content:space-between;gap:16px;padding:14px 18px;flex-wrap:wrap}
        .caja-head h2{margin:0;font-size:18px;text-transform:uppercase;font-weight:900;display:flex;gap:10px;align-items:center}
        .caja-head span.sub{display:block;margin-top:4px;font-size:12px;color:#d1d5db;font-weight:800}
        .filtros{display:flex;gap:8px;flex-wrap:wrap;padding:14px 18px;border-bottom:1px solid var(--line)}
        .chip{display:inline-flex;align-items:center;gap:7px;padding:7px 13px;border-radius:999px;border:1px solid var(--line);background:#fff;color:#334155;text-decoration:none;font-size:11px;font-weight:900;text-transform:uppercase}
        .chip.activo{background:#111;color:var(--yellow);border-color:#111}
        .chip b{background:#f1f5f9;color:#111;border-radius:999px;padding:1px 7px;font-size:10px}
        .chip.activo b{background:var(--yellow);color:#111}
        table{width:100%;border-collapse:collapse}
        th,td{padding:11px 14px;border-bottom:1px solid #eee;text-align:left;font-size:13px;vertical-align:middle}
        th{background:#fafafa;color:#555;text-transform:uppercase;font-size:10px;font-weight:900;letter-spacing:.35px}
        td{font-weight:800;color:#222}
        tr:hover td{background:#fffdf5}
        .modulo{display:inline-flex;align-items:center;gap:6px;padding:3px 9px;border-radius:999px;background:#eef2f7;color:#334155;font-size:10px;font-weight:900;text-transform:uppercase}
        .dias{display:inline-flex;align-items:center;justify-content:center;min-width:82px;padding:3px 9px;border-radius:999px;font-size:10px;font-weight:900;background:#dcfce7;color:#15803d}
        .dias.pronto{background:#fff3cd;color:#a16207}
        .dias.ultimo{background:#fee2e2;color:#b91c1c}
        .acciones{display:flex;gap:7px;justify-content:flex-end}
        .btn{border:0;border-radius:7px;padding:7px 12px;font-size:11px;font-weight:900;text-transform:uppercase;cursor:pointer;display:inline-flex;align-items:center;gap:6px}
        .btn.recuperar{background:var(--yellow);color:#111}
        .btn.recuperar:hover{background:#e0a800}
        .btn.borrar{background:#fee2e2;color:#b91c1c}
        .btn.borrar:hover{background:var(--red);color:#fff}
        .btn.vaciar{background:#2b2b2b;color:#fff}
        .vacio{padding:46px 28px;text-align:center;color:#666;font-weight:900}
        .nota{margin:12px 0 0;color:#69788e;font-size:11px;font-weight:800}
        .detalle{color:#69788e;font-size:11px;font-weight:700;display:block;margin-top:2px}
        body.solo-lectura .admin-only{display:none!important}
        @media(max-width:760px){.content{padding:16px}.acciones{flex-direction:column}}
    </style>
</head>
<body class="<?= $puedeEditar ? 'modo-admin' : 'solo-lectura' ?>">
<?php include 'sidebar.php'; ?>

<main class="main-content">
    <section class="content">
        <?php if ($mensaje !== ''): ?>
            <div class="alerta <?= h($tipoMensaje) ?>"><?= h($mensaje) ?></div>
        <?php endif; ?>
        <?php if ($purgados > 0): ?>
            <div class="alerta"><?= (int)$purgados ?> elemento(s) cumplieron los <?= PAPELERA_DIAS ?> días y se eliminaron definitivamente.</div>
        <?php endif; ?>

        <section class="caja">
            <div class="caja-head">
                <div>
                    <h2><i class="fas fa-trash-can"></i> Papelera</h2>
                    <span class="sub"><?= (int)$totalPapelera ?> elemento(s) recuperables · se eliminan solos a los <?= PAPELERA_DIAS ?> días</span>
                </div>
                <?php if ($puedeEditar && $totalPapelera > 0): ?>
                    <form method="POST" onsubmit="return confirm('¿Vaciar la papelera? Se elimina todo definitivamente.');">
                        <input type="hidden" name="accion" value="vaciar">
                        <button type="submit" class="btn vaciar admin-only"><i class="fas fa-broom"></i> Vaciar papelera</button>
                    </form>
                <?php endif; ?>
            </div>

            <div class="filtros">
                <a class="chip <?= $moduloFiltro === '' ? 'activo' : '' ?>" href="papelera.php">Todo <b><?= (int)$totalPapelera ?></b></a>
                <?php foreach ($etiquetasModulo as $clave => $info): ?>
                    <a class="chip <?= $moduloFiltro === $clave ? 'activo' : '' ?>" href="papelera.php?modulo=<?= h($clave) ?>">
                        <i class="fas <?= h($info[1]) ?>"></i> <?= h($info[0]) ?> <b><?= (int)($porModulo[$clave] ?? 0) ?></b>
                    </a>
                <?php endforeach; ?>
            </div>

            <?php if (!$items): ?>
                <div class="vacio">
                    <?= $moduloFiltro !== '' ? 'No hay nada borrado en esta sección.' : 'La papelera está vacía.' ?>
                </div>
            <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>Qué se borró</th>
                            <th>Sección</th>
                            <th>Sucursal</th>
                            <th>Borrado</th>
                            <th>Se elimina en</th>
                            <?php if ($puedeEditar): ?><th style="text-align:right;">Acciones</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($items as $item):
                        $dias = diasRestantesPapelera((string)$item['borrado_en']);
                        $claseDias = $dias <= 3 ? 'ultimo' : ($dias <= 10 ? 'pronto' : '');
                        $info = $etiquetasModulo[$item['modulo']] ?? [ucfirst((string)$item['modulo']), 'fa-box'];
                    ?>
                        <tr>
                            <td>
                                <?= h($item['etiqueta'] !== '' ? $item['etiqueta'] : 'Registro #' . $item['registro_id']) ?>
                                <span class="detalle">Por <?= h($item['borrado_por'] ?: 'desconocido') ?></span>
                            </td>
                            <td><span class="modulo"><i class="fas <?= h($info[1]) ?>"></i> <?= h($info[0]) ?></span></td>
                            <td><?= h($item['sucursal'] !== '' ? $item['sucursal'] : '—') ?></td>
                            <td><?= h(date('d-m-Y H:i', strtotime((string)$item['borrado_en']))) ?></td>
                            <td><span class="dias <?= $claseDias ?>"><?= $dias ?> día(s)</span></td>
                            <?php if ($puedeEditar): ?>
                                <td>
                                    <div class="acciones">
                                        <form method="POST">
                                            <input type="hidden" name="accion" value="recuperar">
                                            <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                                            <button type="submit" class="btn recuperar admin-only"><i class="fas fa-rotate-left"></i> Recuperar</button>
                                        </form>
                                        <form method="POST" onsubmit="return confirm('¿Eliminar definitivamente? Esto ya no se puede deshacer.');">
                                            <input type="hidden" name="accion" value="borrar">
                                            <input type="hidden" name="id" value="<?= (int)$item['id'] ?>">
                                            <button type="submit" class="btn borrar admin-only"><i class="fas fa-trash"></i> Eliminar ya</button>
                                        </form>
                                    </div>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>

        <p class="nota">
            Al recuperar, el registro vuelve a su maestro con los mismos datos. Si su número original quedó ocupado, entra con uno nuevo.
        </p>
    </section>
</main>
</body>
</html>
