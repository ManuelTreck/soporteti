<?php
require 'conexion.php';
require 'auth.php';

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function textoChip($valor, int $max): string {
    $valor = trim((string)($valor ?? ''));
    return function_exists('mb_substr') ? mb_substr($valor, 0, $max, 'UTF-8') : substr($valor, 0, $max);
}

function asegurarTablaChips(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS chips_moviles (
            id INT AUTO_INCREMENT PRIMARY KEY,
            pcs VARCHAR(40) NOT NULL,
            sim VARCHAR(80) NOT NULL,
            encargado VARCHAR(180) NOT NULL,
            notas TEXT DEFAULT NULL,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            actualizado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_pcs (pcs),
            KEY idx_sim (sim),
            KEY idx_encargado (encargado)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

try {
    asegurarTablaChips($pdo);
} catch (Throwable $e) {
    die('Error preparando modulo de chips: ' . h($e->getMessage()));
}

$mensaje = '';
$tipoMensaje = 'ok';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bloquearSiNoAdmin();
    $accion = $_POST['accion'] ?? '';

    if ($accion === 'guardar') {
        $id = (int)($_POST['id'] ?? 0);
        $pcs = textoChip($_POST['pcs'] ?? '', 40);
        $sim = textoChip($_POST['sim'] ?? '', 80);
        $encargado = textoChip($_POST['encargado'] ?? '', 180);
        $notas = textoChip($_POST['notas'] ?? '', 1000);

        if ($pcs === '' || $sim === '' || $encargado === '') {
            $mensaje = 'Debes ingresar PCS, SIM y encargado.';
            $tipoMensaje = 'bad';
        } else {
            try {
                if ($id > 0) {
                    $stmt = $pdo->prepare("
                        UPDATE chips_moviles
                        SET pcs = ?, sim = ?, encargado = ?, notas = ?
                        WHERE id = ?
                    ");
                    $stmt->execute([$pcs, $sim, $encargado, $notas, $id]);
                    $mensaje = 'Chip actualizado correctamente.';
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO chips_moviles (pcs, sim, encargado, notas)
                        VALUES (?, ?, ?, ?)
                    ");
                    $stmt->execute([$pcs, $sim, $encargado, $notas]);
                    $mensaje = 'Chip registrado correctamente.';
                }
            } catch (Throwable $e) {
                $mensaje = 'Error al guardar: ' . $e->getMessage();
                $tipoMensaje = 'bad';
            }
        }
    }

    if ($accion === 'eliminar') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            $pdo->prepare("DELETE FROM chips_moviles WHERE id = ?")->execute([$id]);
            $mensaje = 'Chip eliminado correctamente.';
        } catch (Throwable $e) {
            $mensaje = 'Error al eliminar: ' . $e->getMessage();
            $tipoMensaje = 'bad';
        }
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$where = [];
$params = [];

if ($q !== '') {
    $where[] = "(pcs LIKE ? OR sim LIKE ? OR encargado LIKE ? OR notas LIKE ?)";
    $like = '%' . $q . '%';
    $params = [$like, $like, $like, $like];
}

$sqlWhere = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
$stmt = $pdo->prepare("SELECT * FROM chips_moviles $sqlWhere ORDER BY encargado ASC, pcs ASC, id DESC");
$stmt->execute($params);
$chips = $stmt->fetchAll(PDO::FETCH_ASSOC);
$puedeEditar = esAdmin();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Chips - Soporte IT</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/estilos.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root{--yellow:#ffc107;--black:#111;--bg:#f4f5f7;--line:#e5e7eb;--green:#16a34a;--red:#dc3545;}
        *{box-sizing:border-box}
        body{margin:0;background:var(--bg);color:#111;font-family:Arial,Helvetica,sans-serif;overflow:hidden}
        .main-content{height:100vh;background:var(--bg);display:flex;flex-direction:column;overflow:hidden}
        .content{height:100vh;overflow-y:auto;overflow-x:hidden;padding:24px 32px 42px}
        .alerta{margin:0 0 16px;background:#fff;border:1px solid #d1fae5;border-left:6px solid var(--green);border-radius:8px;padding:12px 15px;font-weight:900;color:#065f46;box-shadow:0 5px 14px rgba(0,0,0,.04)}
        .alerta.bad{border-color:#fecaca;border-left-color:var(--red);color:#991b1b}
        .maestro{background:#fff;border:1px solid var(--line);border-radius:8px;box-shadow:0 6px 18px rgba(0,0,0,.04);overflow:hidden}
        .maestro-head{min-height:62px;background:#111;color:#fff;border-top:5px solid var(--yellow);display:flex;align-items:center;justify-content:space-between;gap:16px;padding:14px 18px}
        .maestro-title h2{margin:0;font-size:18px;text-transform:uppercase;font-weight:900;display:flex;gap:10px;align-items:center}
        .maestro-title span{display:block;margin-top:4px;font-size:12px;color:#d1d5db;font-weight:800}
        .toolbar{padding:16px 18px;background:#fff;border-bottom:1px solid var(--line)}
        .filters{display:grid;grid-template-columns:minmax(260px,1fr) auto;gap:10px;align-items:end}
        label{display:block;font-size:10px;font-weight:900;text-transform:uppercase;color:#555;margin-bottom:7px}
        .form-control{width:100%;height:42px;border:1px solid #d1d5db;border-radius:8px;padding:0 12px;font-weight:800;background:#fff;color:#111;outline:none}
        textarea.form-control{height:86px;padding:11px 12px;resize:vertical}
        .form-control:focus{border-color:var(--yellow);box-shadow:0 0 0 3px rgba(255,193,7,.14)}
        .btn{height:38px;border:0;border-radius:8px;padding:0 13px;font-weight:900;text-transform:uppercase;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:7px;font-size:11px;white-space:nowrap}
        .btn.icon-btn{width:34px;height:32px;padding:0;border-radius:7px}
        .btn.yellow{background:var(--yellow);color:#111}.btn.dark{background:#111;color:#fff}.btn.red{background:var(--red);color:#fff}.btn.gray{background:#e5e7eb;color:#111}
        .table-wrap{overflow-x:auto;overflow-y:visible}
        table{width:100%;border-collapse:collapse;min-width:760px}
        th,td{padding:13px 14px;border-bottom:1px solid #eee;text-align:left;vertical-align:middle;font-size:13px}
        th{background:#fafafa;color:#555;text-transform:uppercase;font-size:10px;font-weight:900;letter-spacing:.35px}
        td{font-weight:800;color:#222}
        tr:hover td{background:#fffdf5}
        .mono{font-family:Consolas,monospace;font-weight:900}
        .muted{color:#777;font-weight:700}
        .actions-col{width:58px;text-align:center}
        .actions-cell{text-align:center}
        .empty{padding:42px 28px;text-align:center;color:#666;font-weight:900}
        .modal-backdrop{position:fixed;inset:0;background:rgba(0,0,0,.58);z-index:3000;display:none;align-items:center;justify-content:center;padding:24px}
        .modal-backdrop.open{display:flex}
        .modal{width:min(640px,100%);max-height:92vh;overflow:auto;background:#fff;border-radius:8px;box-shadow:0 24px 70px rgba(0,0,0,.35)}
        .modal-head{height:58px;background:#111;color:#fff;border-top:5px solid var(--yellow);display:flex;align-items:center;justify-content:space-between;padding:0 18px}
        .modal-head h3{margin:0;font-size:16px;text-transform:uppercase;font-weight:900;display:flex;gap:9px;align-items:center}
        .modal-body{padding:18px}
        .form-grid{display:grid;grid-template-columns:1fr;gap:14px}
        .form-actions{display:flex;align-items:center;justify-content:flex-end;gap:10px;margin-top:16px}
        .form-actions .delete-btn{margin-right:auto}
        body.solo-lectura .admin-only{display:none!important}
        @media(max-width:700px){.content{padding:16px}.maestro-head{align-items:flex-start;flex-direction:column}.filters{grid-template-columns:1fr}.btn{width:100%}}


/* =========================================================
   DOS COLUMNAS: MAESTRO FIJO Y LISTADO
   El mismo diseño de usuarios, equipos, impresoras y remotos: el maestro a la
   izquierda y el listado a la derecha, las dos cajas partiendo a la misma
   altura y cada una con su propio scroll.
   ========================================================= */
.content { height: 100vh !important; overflow: hidden !important; padding: 16px !important; }
.page-dos-columnas {
    display: flex;
    gap: 16px;
    align-items: stretch;
    height: calc(100vh - 32px);
    min-height: 0;
}
.page-dos-columnas .form-column {
    flex: 0 0 340px;
    width: 340px;
    max-width: 340px;
    min-height: 0;
    overflow: hidden;
}
.page-dos-columnas .table-column {
    flex: 1 1 auto;
    min-width: 0;
    min-height: 0;
    overflow: hidden;
}
.page-dos-columnas .maestro {
    display: flex;
    flex-direction: column;
    height: 100%;
    min-height: 0;
    overflow: hidden;
}
.page-dos-columnas .maestro-head,
.page-dos-columnas .toolbar { flex: 0 0 auto; }
.page-dos-columnas .table-wrap {
    flex: 1 1 auto;
    min-height: 0;
    overflow-y: auto;
    overflow-x: auto;
    scrollbar-gutter: stable;
}

/* El formulario se desplaza dentro y los botones quedan pegados abajo. */
.cuerpo-maestro {
    flex: 1 1 auto;
    min-height: 0;
    overflow-y: auto;
    padding: 16px 16px 0;
    display: flex;
    flex-direction: column;
}
.cuerpo-maestro .form-grid { flex: 0 0 auto; gap: 11px; }
.cuerpo-maestro .form-control { height: 38px; }
.cuerpo-maestro textarea.form-control { height: 70px; }
/* Los tres botones en una línea. Ojo: acá no se toca el display, que Eliminar
   se muestra y se esconde por estilo en línea desde el JS. */
.cuerpo-maestro .form-actions {
    position: sticky;
    bottom: 0;
    background: #fff;
    display: flex;
    flex-wrap: nowrap;
    align-items: center;
    justify-content: flex-start;
    gap: 7px;
    margin-top: 14px;
    padding: 10px 0 14px;
    border-top: 1px solid var(--line);
}
.cuerpo-maestro .form-actions .btn {
    flex: 1 1 0;
    min-width: 0;
    height: 40px;
    padding: 0 6px;
    font-size: 11px;
    white-space: nowrap;
    overflow: hidden;
}
.cuerpo-maestro .form-actions .delete-btn { margin-right: 0; }


/* =========================================================
   LA GRILLA
   Un dato por celda, una línea por celda, filas del alto de una línea.
   ========================================================= */
#chipsTable { table-layout: fixed; min-width: 720px; font-size: 12px; }
/* Cabecera fija: va pegada en el thead completo, que es donde el sticky toma. */
#chipsTable thead { position: sticky; top: 0; z-index: 6; }
#chipsTable thead th {
    background: #111;
    color: #fff;
    height: 30px;
    padding: 4px 8px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .3px;
    text-align: left;
    border: 1px solid #2b2b2b;
    border-bottom: 2px solid var(--yellow);
    white-space: nowrap;
}
#chipsTable tbody tr { background: #fff; }
#chipsTable tbody tr:nth-child(even) { background: #fafbfc; }
#chipsTable tbody tr:hover td { background: #fff8e1; }
body.modo-admin #chipsTable tbody tr { cursor: pointer; }
#chipsTable tbody td {
    height: 26px;
    padding: 3px 8px;
    border: 1px solid #e9edf2;
    vertical-align: middle;
    font-size: 12px;
    font-weight: 700;
    color: #111;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    line-height: 1.2;
}
#chipsTable tbody td b { font-weight: 900; font-size: 12px; }
#chipsTable .mono { font-family: Consolas, monospace; font-weight: 800; font-size: 11px; }
#chipsTable .vacio { color: #c4cad1; font-weight: 700; }

#chipsTable thead th.col-num { width: 40px; }
#chipsTable thead th.col-pcs { width: 130px; }
#chipsTable thead th.col-sim { width: 200px; }
/* Solo el cuerpo: en la cabecera el "#" queda blanco como los otros rótulos. */
#chipsTable tbody .col-num {
    text-align: right;
    color: #9aa3ad;
    font-weight: 700;
    background: #f4f6f8;
}
#chipsTable tbody tr:hover .col-num { background: #f3e7c0; }

/* La fila que se está editando queda marcada. */
#chipsTable tbody tr.fila-en-maestro td {
    background: #fff8e1;
    box-shadow: inset 0 0 0 1px var(--yellow);
}

@media (max-width: 1200px) {
    .page-dos-columnas .form-column { flex: 0 0 300px; width: 300px; max-width: 300px; }
}

/* =========================================================
   LA FICHA DEL CHIP
   Lo mismo que en usuarios, equipos, impresoras y remotos: el maestro fijo de la
   izquierda ya no se muestra y al apretar una fila entra este panel por la
   derecha. El formulario sigue en la página, escondido, porque de ahí sale el
   borrado.
   ========================================================= */
.page-dos-columnas .form-column { display: none !important; }
.page-dos-columnas .table-column { flex: 1 1 auto !important; width: 100% !important; max-width: none !important; }

.chip-titulo-acciones { margin-left: auto; }
.btn-nuevo-chip {
    height: 34px;
    border: 1px solid #111;
    border-radius: 8px;
    background: #111;
    color: var(--yellow);
    font-family: inherit;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .3px;
    padding: 0 14px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    white-space: nowrap;
}
.btn-nuevo-chip:hover { background: var(--yellow); color: #111; }
.maestro-head { display: flex; align-items: center; gap: 12px; }

.panel-chip {
    position: fixed;
    top: 0;
    right: 0;
    bottom: 0;
    width: min(680px, 52vw);
    background: #f3f5f8;
    border-left: 1px solid #d7dde5;
    box-shadow: -18px 0 40px rgba(0,0,0,.18);
    z-index: 1400;
    display: none;
    flex-direction: column;
}
.panel-chip.abierto { display: flex; }
.panel-chip-head {
    flex: 0 0 auto;
    background: #111;
    border-bottom: 3px solid var(--yellow);
    padding: 14px 18px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}
.panel-chip-quien { display: flex; align-items: center; gap: 13px; min-width: 0; }
.panel-chip-icono {
    flex: 0 0 auto;
    width: 46px;
    height: 46px;
    border-radius: 999px;
    background: var(--yellow);
    color: #111;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 18px;
}
.panel-chip-head h2 { margin: 0; font-size: 18px; font-weight: 900; color: #fff; line-height: 1.15; }
.panel-chip-head .sub { display: block; margin-top: 3px; font-size: 11px; font-weight: 800; color: #cbd5e1; }
.chip-accion-borrar {
    margin-top: 6px;
    background: none;
    border: 0;
    padding: 0;
    font-family: inherit;
    font-size: 11px;
    font-weight: 900;
    color: #ff9b9b;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 6px;
}
.chip-accion-borrar:hover:not(:disabled) { color: #fff; text-decoration: underline; }
.chip-accion-borrar:disabled { color: #6b7280; cursor: default; }
.panel-chip-cerrar { background: none; border: 0; color: #fff; font-size: 30px; line-height: 1; cursor: pointer; padding: 0 4px; }
.panel-chip-cerrar:hover { color: var(--yellow); }

#formFichaChip { flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column; }
.panel-chip-cuerpo { flex: 1 1 auto; min-height: 0; overflow-y: auto; padding: 18px; }
.panel-chip-pie {
    flex: 0 0 auto;
    display: flex;
    gap: 9px;
    padding: 12px 18px;
    border-top: 1px solid var(--line);
    background: #fff;
}
.btn-chip-guardar,
.btn-chip-cancelar {
    height: 34px;
    border-radius: 6px;
    padding: 0 16px;
    font-family: inherit;
    font-size: 12.5px;
    font-weight: 800;
    cursor: pointer;
    white-space: nowrap;
}
.btn-chip-guardar { border: 1px solid #111; background: #111; color: var(--yellow); }
.btn-chip-guardar:hover { background: var(--yellow); border-color: var(--yellow); color: #111; }
.btn-chip-cancelar { border: 1px solid #cfd6de; background: #fff; color: #4b5563; }
.btn-chip-cancelar:hover { background: #f3f5f8; color: #111; }

.chip-grupo { background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 14px 16px; margin-bottom: 13px; }
.chip-grupo-titulo {
    margin: 0 0 12px;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .5px;
    color: #111;
    border-left: 4px solid var(--yellow);
    padding-left: 9px;
}
.chip-datos { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px 18px; }
.chip-dato { min-width: 0; }
.chip-dato.ancho { grid-column: 1 / -1; }
.chip-dato .rotulo {
    display: block;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .4px;
    color: #6b7684;
    margin-bottom: 3px;
}
.chip-dato input,
.chip-dato textarea {
    width: 100%;
    height: 40px;
    border: 1px solid #d5dae1;
    border-radius: 8px;
    padding: 0 11px;
    font-size: 13px;
    font-weight: 800;
    color: #111;
    background: #fff;
    outline: none;
    font-family: inherit;
    box-sizing: border-box;
}
.chip-dato textarea { height: 78px; padding: 9px 11px; resize: vertical; line-height: 1.35; }
.chip-dato input:focus,
.chip-dato textarea:focus { border-color: var(--yellow); box-shadow: 0 0 0 3px rgba(255,193,7,.18); }
.chip-dato .mono-campo { font-family: Consolas, monospace; }

@media (max-width: 1100px) {
    .panel-chip { width: 100%; }
    .chip-datos { grid-template-columns: minmax(0, 1fr); }
}
    </style>
</head>
<body class="<?= $puedeEditar ? 'modo-admin' : 'solo-lectura' ?>">
<?php include 'sidebar.php'; ?>

<main class="main-content">
    <section class="content">
        <?php if ($mensaje !== ''): ?>
            <div class="alerta <?= h($tipoMensaje) ?>"><?= h($mensaje) ?></div>
        <?php endif; ?>

        <div class="page-dos-columnas">

        <?php if ($puedeEditar): ?>
        <?php /* El maestro, fijo a la izquierda: el mismo diseño de usuarios,
                 equipos, impresoras y remotos. Antes esto era una ventana que
                 tapaba el listado. */ ?>
        <div class="form-column">
            <section class="maestro">
                <div class="maestro-head">
                    <div class="maestro-title">
                        <h2><i class="fas fa-sim-card"></i> Crear / editar chip</h2>
                        <span id="chipMaestroSub">Aprieta una fila del listado para cargarla acá.</span>
                    </div>
                    <button type="button" class="btn yellow admin-only" onclick="nuevoChipMaestro()" title="Dejar el formulario en blanco para cargar un chip nuevo"><i class="fas fa-plus"></i> Nuevo</button>
                </div>

                <form method="POST" id="formChip" autocomplete="off" class="cuerpo-maestro">
                    <input type="hidden" name="id" id="id">

                    <div class="form-grid">
                        <div>
                            <label>PCS</label>
                            <input class="form-control" type="text" name="pcs" id="pcs" placeholder="Ej: 56962335629" required>
                        </div>
                        <div>
                            <label>SIM</label>
                            <input class="form-control" type="text" name="sim" id="sim" placeholder="Ej: 89560100001394955276" required>
                        </div>
                        <div>
                            <label>Encargado</label>
                            <input class="form-control" type="text" name="encargado" id="encargado" placeholder="Persona que lo tiene a cargo" required>
                        </div>
                        <div>
                            <label>Notas</label>
                            <textarea class="form-control" name="notas" id="notas" placeholder="Observaciones opcionales"></textarea>
                        </div>
                    </div>

                    <?php /* Los tres en una línea y pegados al pie, como en las otras secciones. */ ?>
                    <div class="form-actions">
                        <button type="submit" class="btn yellow" name="accion" value="guardar"><i class="fas fa-save"></i> Guardar</button>
                        <button type="button" class="btn gray" onclick="limpiarFormularioChip()"><i class="fas fa-rotate-left"></i> Limpiar</button>
                        <button type="submit" class="btn red delete-btn" id="btnEliminarChip" name="accion" value="eliminar" formnovalidate style="display:none" onclick="return confirm('Seguro que quieres eliminar este chip?');"><i class="fas fa-trash"></i> Eliminar</button>
                    </div>
                </form>
            </section>
        </div>
        <?php endif; ?>

        <div class="table-column">
        <section class="maestro">
            <?php /* Un solo título, con el botón de crear al lado: el maestro de la
                     izquierda ya no se muestra. */ ?>
            <div class="maestro-head">
                <div class="maestro-title">
                    <h2><i class="fas fa-list"></i> Listado de Chips</h2>
                    <span><?= count($chips) ?> resultado(s)</span>
                </div>
                <?php if ($puedeEditar): ?>
                    <div class="chip-titulo-acciones">
                        <button type="button" class="btn-nuevo-chip" onclick="nuevaFichaChip()">
                            <i class="fas fa-plus"></i> Nuevo chip
                        </button>
                    </div>
                <?php endif; ?>
            </div>

            <div class="toolbar">
                <form method="GET" class="filters">
                    <div>
                        <label>Buscar</label>
                        <input class="form-control" type="text" name="q" value="<?= h($q) ?>" placeholder="PCS, SIM o encargado...">
                    </div>
                    <button type="submit" class="btn dark"><i class="fas fa-search"></i> Filtrar</button>
                </form>
            </div>

            <div class="table-wrap">
                <?php if (!$chips): ?>
                    <div class="empty">No hay chips registrados.</div>
                <?php else: ?>
                <table id="chipsTable">
                    <thead>
                        <tr>
                            <?php /* Un dato por celda y una línea por celda, igual que en las
                                     otras secciones. */ ?>
                            <th class="col-num">#</th>
                            <th class="col-pcs">PCS</th>
                            <th class="col-sim">SIM</th>
                            <th style="width:30%;">Encargado</th>
                            <?php /* Sin ancho: se queda con lo que sobre, así las columnas
                                     angostas mantienen su medida exacta. */ ?>
                            <th>Notas</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php $filaNumChip = 0; ?>
                    <?php foreach ($chips as $chip):
                        $filaNumChip++;
                        $jsonEdit = [
                            'id' => (int)$chip['id'],
                            'pcs' => $chip['pcs'] ?? '',
                            'sim' => $chip['sim'] ?? '',
                            'encargado' => $chip['encargado'] ?? '',
                            'notas' => $chip['notas'] ?? ''
                        ];
                        $vacioChip = '<span class="vacio">—</span>';
                        $pcsChip = trim((string)($chip['pcs'] ?? ''));
                        $simChip = trim((string)($chip['sim'] ?? ''));
                        $encChip = trim((string)($chip['encargado'] ?? ''));
                        $notaChip = trim((string)($chip['notas'] ?? ''));
                    ?>
                        <tr data-chip-id="<?= (int)$chip['id'] ?>"
                            <?php if ($puedeEditar): ?>data-record='<?= h(json_encode($jsonEdit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_APOS)) ?>' onclick="abrirFichaChip(this)" title="Aprieta la fila para cargar este chip en el maestro"<?php endif; ?>>
                            <td class="col-num"><?= (int)$filaNumChip ?></td>
                            <td class="col-pcs" title="<?= h($pcsChip) ?>"><?= $pcsChip !== '' ? '<span class="mono">' . h($pcsChip) . '</span>' : $vacioChip ?></td>
                            <td class="col-sim" title="<?= h($simChip) ?>"><?= $simChip !== '' ? '<span class="mono">' . h($simChip) . '</span>' : $vacioChip ?></td>
                            <td title="<?= h($encChip) ?>"><?= $encChip !== '' ? '<b>' . h($encChip) . '</b>' : $vacioChip ?></td>
                            <td title="<?= h($notaChip) ?>"><?= $notaChip !== '' ? h($notaChip) : $vacioChip ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
        </section>
        </div>

        </div>
    </section>
</main>

<?php if ($puedeEditar): ?>
<?php /*
   LA FICHA DEL CHIP
   Se aprieta una fila y entra este panel por la derecha, igual que en las otras
   secciones. Los datos vienen con la fila, así que no se pide nada al servidor.
*/ ?>
<aside id="panelChip" class="panel-chip" aria-hidden="true">
    <div class="panel-chip-head">
        <div class="panel-chip-quien">
            <span class="panel-chip-icono"><i class="fas fa-sim-card"></i></span>
            <div>
                <h2 id="chipFichaNombre">Ficha del chip</h2>
                <span class="sub" id="chipFichaSub"></span>
                <?php /* El borrado usa el mismo POST del maestro: por eso el botón vive
                         fuera del formulario pero apunta a él con "form". */ ?>
                <button type="submit" class="chip-accion-borrar" id="chipFichaBorrar"
                        form="formFichaChip" name="accion" value="eliminar" formnovalidate
                        onclick="return confirm('¿Seguro que quieres eliminar este chip?');">
                    <i class="fas fa-trash"></i> Eliminar chip
                </button>
            </div>
        </div>
        <button type="button" class="panel-chip-cerrar" onclick="cerrarFichaChip()" title="Cerrar la ficha (Esc)">&times;</button>
    </div>

    <form method="POST" id="formFichaChip" autocomplete="off" onsubmit="return confirmarGuardarFichaChip(event)">
        <input type="hidden" name="id" id="chipf_id">

        <div class="panel-chip-cuerpo" id="chipPanelCuerpo"></div>

        <div class="panel-chip-pie">
            <button type="submit" class="btn-chip-guardar" name="accion" value="guardar">Guardar cambios</button>
            <button type="button" class="btn-chip-cancelar" onclick="cerrarFichaChip()">Cancelar cambios</button>
        </div>
    </form>
</aside>
<?php endif; ?>

<script>
function setVal(id, value){
    const el = document.getElementById(id);
    if(el) el.value = value || '';
}

/* Deja dicho arriba del maestro qué chip se está editando. */
function textoMaestroChip(data){
    const sub = document.getElementById('chipMaestroSub');
    if(!sub) return;
    if(!data){
        sub.textContent = 'Aprieta una fila del listado para cargarla acá.';
        return;
    }
    const partes = [];
    if(data.encargado) partes.push(data.encargado);
    if(data.pcs) partes.push('PCS ' + data.pcs);
    sub.textContent = 'Editando: ' + (partes.length ? partes.join(' · ') : 'chip sin datos');
}

/* Marca en el listado la fila que se está editando. */
function marcarFilaChip(id){
    document.querySelectorAll('#chipsTable tbody tr.fila-en-maestro')
        .forEach(tr => tr.classList.remove('fila-en-maestro'));
    const clave = String(id || '').trim();
    if(clave === '') return;
    const fila = document.querySelector('#chipsTable tbody tr[data-chip-id="' + clave + '"]');
    if(fila) fila.classList.add('fila-en-maestro');
}

function limpiarFormularioChip(){
    const form = document.getElementById('formChip');
    if(form) form.reset();
    setVal('id', '');
    const btnEliminar = document.getElementById('btnEliminarChip');
    if(btnEliminar) btnEliminar.style.display = 'none';
    marcarFilaChip('');
    textoMaestroChip(null);
}

/* Botón "Nuevo": deja el maestro en blanco y pone el foco en el PCS. */
function nuevoChipMaestro(){
    limpiarFormularioChip();
    const sub = document.getElementById('chipMaestroSub');
    if(sub) sub.textContent = 'Chip nuevo: llena los datos y guarda.';
    const pcs = document.getElementById('pcs');
    if(pcs) pcs.focus();
}

/* =========================================================
   LA FICHA DEL CHIP
   El panel ancho que se abre encima del listado. Los datos vienen con la fila,
   así que abrir es instantáneo. El maestro escondido se sigue cargando porque de
   ahí sale el borrado.
   ========================================================= */
let chipEnFicha = null;

function escaparChip(v){
    return String(v == null ? '' : v).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
}

function campoChip(rotulo, nombre, valor, opciones){
    const o = opciones || {};
    const id = 'chipf_' + nombre;
    const control = o.textarea
        ? '<textarea name="' + nombre + '" id="' + id + '" placeholder="' + escaparChip(o.pista || '') + '"' +
          (o.requerido ? ' required' : '') + '>' + escaparChip(String(valor ?? '').trim()) + '</textarea>'
        : '<input type="text" name="' + nombre + '" id="' + id + '" class="' + (o.mono ? 'mono-campo' : '') + '"' +
          ' value="' + escaparChip(String(valor ?? '').trim()) + '" placeholder="' + escaparChip(o.pista || '') + '"' +
          (o.requerido ? ' required' : '') + '>';

    return '<div class="chip-dato' + (o.ancho ? ' ancho' : '') + '">' +
           '<label class="rotulo" for="' + id + '">' + escaparChip(rotulo) + '</label>' + control + '</div>';
}

function pintarFichaChip(d){
    const datos = d || {};
    document.getElementById('chipf_id').value = datos.id || '';
    document.getElementById('chipPanelCuerpo').innerHTML =
        '<div class="chip-grupo"><h3 class="chip-grupo-titulo">Datos del chip</h3><div class="chip-datos">' +
        campoChip('PCS', 'pcs', datos.pcs, {mono: true, requerido: true, pista: 'Ej: 56962335629'}) +
        campoChip('SIM', 'sim', datos.sim, {mono: true, requerido: true, pista: 'Ej: 89560100001394955276'}) +
        campoChip('Encargado', 'encargado', datos.encargado, {ancho: true, requerido: true, pista: 'Persona que lo tiene a cargo'}) +
        campoChip('Notas', 'notas', datos.notas, {ancho: true, textarea: true, pista: 'Observaciones opcionales'}) +
        '</div></div>';
}

function abrirFichaChip(fila){
    const panel = document.getElementById('panelChip');
    const datos = JSON.parse(fila.dataset.record || '{}');
    if(!panel){ editarChip(fila); return; }

    /* El maestro escondido se sigue cargando: de ahí sale el borrado. */
    editarChip(fila);
    chipEnFicha = datos;

    document.getElementById('chipFichaNombre').textContent = datos.encargado || datos.pcs || 'Chip sin encargado';
    document.getElementById('chipFichaSub').textContent =
        ['PCS ' + (datos.pcs || 'sin PCS'), datos.sim ? 'SIM ' + datos.sim : ''].filter(Boolean).join(' · ');

    const borrar = document.getElementById('chipFichaBorrar');
    if(borrar) borrar.disabled = false;

    pintarFichaChip(datos);
    panel.classList.add('abierto');
    panel.setAttribute('aria-hidden', 'false');
}

/* Un chip nuevo: la misma ficha en blanco. Sin id, el servidor lo crea. */
function nuevaFichaChip(){
    const panel = document.getElementById('panelChip');
    if(!panel){ nuevoChipMaestro(); return; }

    limpiarFormularioChip();
    chipEnFicha = null;
    document.getElementById('chipFichaNombre').textContent = 'Chip nuevo';
    document.getElementById('chipFichaSub').textContent = 'Llena los datos y aprieta Guardar cambios';
    const borrar = document.getElementById('chipFichaBorrar');
    if(borrar) borrar.disabled = true;

    pintarFichaChip({});
    panel.classList.add('abierto');
    panel.setAttribute('aria-hidden', 'false');

    const pcs = document.getElementById('chipf_pcs');
    if(pcs) pcs.focus();
}

function cerrarFichaChip(){
    const panel = document.getElementById('panelChip');
    if(!panel) return;
    panel.classList.remove('abierto');
    panel.setAttribute('aria-hidden', 'true');
    marcarFilaChip('');
}

function confirmarGuardarFichaChip(event){
    /* Si el que mandó fue "Eliminar", ya preguntó su propio aviso. */
    const boton = event.submitter;
    if(boton && boton.value === 'eliminar') return true;

    const pcs = document.getElementById('chipf_pcs');
    const encargado = document.getElementById('chipf_encargado');
    if(!confirm('¿Guardar los cambios de este chip?\n\nPCS ' + (pcs ? pcs.value : '') +
                ' · ' + (encargado && encargado.value ? encargado.value : 'sin encargado'))){
        event.preventDefault();
        return false;
    }
    return true;
}

document.addEventListener('keydown', function(e){
    if(e.key === 'Escape') cerrarFichaChip();
});

/* Se aprieta una fila y el chip se carga en el maestro de la izquierda. */
function editarChip(fila){
    const data = JSON.parse(fila.dataset.record || '{}');
    setVal('id', data.id);
    setVal('pcs', data.pcs);
    setVal('sim', data.sim);
    setVal('encargado', data.encargado);
    setVal('notas', data.notas);
    const btnEliminar = document.getElementById('btnEliminarChip');
    if(btnEliminar) btnEliminar.style.display = 'inline-flex';
    marcarFilaChip(data.id);
    textoMaestroChip(data);
    const form = document.getElementById('formChip');
    if(form) form.scrollTo({top: 0, behavior: 'smooth'});
}

/*
   Misma regla que en las otras secciones: el maestro se baja hasta quedar a la
   altura del listado, pero solo con lo que sobre. Acá las dos cajas arrancan
   igual, así que en la práctica queda en línea.
*/
function alinearMaestroChips(){
    const col = document.querySelector('.page-dos-columnas .form-column');
    const caja = col ? col.querySelector('.maestro') : null;
    const form = document.getElementById('formChip');
    const referencia = document.querySelector('.table-column > .maestro');
    if(!col || !caja || !form || !referencia) return;

    col.style.paddingTop = '0px';
    const dif = Math.round(referencia.getBoundingClientRect().top - col.getBoundingClientRect().top);
    if(dif <= 0) return;

    const necesita = caja.clientHeight + (form.scrollHeight - form.clientHeight);
    const sobra = Math.round(col.clientHeight - necesita);
    col.style.paddingTop = Math.max(0, Math.min(dif, sobra)) + 'px';
}

document.addEventListener('DOMContentLoaded', alinearMaestroChips);
window.addEventListener('load', alinearMaestroChips);
window.addEventListener('resize', alinearMaestroChips);
</script>
</body>
</html>
