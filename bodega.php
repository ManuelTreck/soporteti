<?php
require 'conexion.php';
require 'auth.php';

function h($v) { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function nfmt($n) { return number_format((float)$n, 0, ',', '.'); }
function mesEs($fecha) {
    $meses = [1=>'Enero',2=>'Febrero',3=>'Marzo',4=>'Abril',5=>'Mayo',6=>'Junio',7=>'Julio',8=>'Agosto',9=>'Septiembre',10=>'Octubre',11=>'Noviembre',12=>'Diciembre'];
    $ts = strtotime($fecha ?: date('Y-m-d'));
    return ($meses[(int)date('n', $ts)] ?? date('F', $ts)) . ' ' . date('Y', $ts);
}

function limpiarProductoBodega($txt) {
    $txt = trim((string)$txt);
    $txt = preg_replace('/\s+/', ' ', $txt);
    return $txt;
}

function normalizarProductoBodega($txt) {
    $txt = limpiarProductoBodega($txt);
    $txt = mb_strtolower($txt, 'UTF-8');
    $txt = strtr($txt, [
        'á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ñ'=>'n','ü'=>'u',
        'Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ú'=>'u','Ñ'=>'n','Ü'=>'u'
    ]);
    $txt = preg_replace('/[^a-z0-9]+/u', ' ', $txt);
    return trim(preg_replace('/\s+/', ' ', $txt));
}

function buscarItemBodega(PDO $pdo, $producto) {
    $needle = normalizarProductoBodega($producto);
    if ($needle === '') return null;
    $stmt = $pdo->query("SELECT id, nombre, stock_actual FROM bodega_items ORDER BY id ASC");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (normalizarProductoBodega($row['nombre'] ?? '') === $needle) return $row;
    }
    return null;
}

$alerta = '';
$alerta_tipo = 'ok';

// Tablas base, por si faltan.
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS bodega_items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        nombre VARCHAR(180) NOT NULL,
        categoria VARCHAR(80) DEFAULT 'Insumo',
        stock_actual INT NOT NULL DEFAULT 0,
        stock_minimo INT NOT NULL DEFAULT 0,
        precio_unitario DECIMAL(12,2) NOT NULL DEFAULT 0,
        creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        actualizado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_nombre (nombre)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS bodega_compras (
        id INT AUTO_INCREMENT PRIMARY KEY,
        item_id INT NOT NULL,
        cantidad INT NOT NULL DEFAULT 1,
        costo_unitario DECIMAL(12,2) NOT NULL DEFAULT 0,
        fecha_compra DATE NOT NULL,
        comentario VARCHAR(255) DEFAULT NULL,
        creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_item (item_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS bodega_asignaciones (
        id INT AUTO_INCREMENT PRIMARY KEY,
        item_id INT NOT NULL,
        rut_usuario VARCHAR(30) DEFAULT NULL,
        nombre_usuario VARCHAR(180) DEFAULT NULL,
        cantidad INT NOT NULL DEFAULT 1,
        fecha_asignacion DATE NOT NULL,
        comentario VARCHAR(255) DEFAULT NULL,
        creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_item (item_id),
        KEY idx_usuario (rut_usuario)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (Throwable $e) {
    $alerta = 'Error preparando tablas: ' . $e->getMessage();
    $alerta_tipo = 'bad';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';

    // ENTRADA SIMPLE: producto escrito + cantidad. Si no existe, lo crea.
    if ($accion === 'entrada_stock') {
        $producto = trim((string)($_POST['producto'] ?? ''));
        $cantidad = max(1, (int)($_POST['cantidad'] ?? 1));
        $fecha = date('Y-m-d');

        if ($producto === '') {
            $alerta = 'Debes escribir el nombre del producto.';
            $alerta_tipo = 'bad';
        } else {
            try {
                $pdo->beginTransaction();

                $producto = limpiarProductoBodega($producto);
                $itemExistente = buscarItemBodega($pdo, $producto);
                $item_id = $itemExistente ? (int)$itemExistente['id'] : 0;

                if (!$item_id) {
                    $stmtIns = $pdo->prepare("INSERT INTO bodega_items (nombre, categoria, stock_actual, stock_minimo, precio_unitario) VALUES (?, 'Insumo', 0, 0, 0)");
                    $stmtIns->execute([$producto]);
                    $item_id = (int)$pdo->lastInsertId();
                }

                $pdo->prepare("INSERT INTO bodega_compras (item_id, cantidad, costo_unitario, fecha_compra, comentario) VALUES (?, ?, 0, ?, 'Entrada de stock')")
                    ->execute([$item_id, $cantidad, $fecha]);

                $pdo->prepare("UPDATE bodega_items SET stock_actual = stock_actual + ? WHERE id = ?")
                    ->execute([$cantidad, $item_id]);

                $pdo->commit();
                $alerta = 'Entrada registrada. Se sumaron ' . $cantidad . ' unidad(es) a ' . $producto . '.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $alerta = 'Error al sumar stock: ' . $e->getMessage();
                $alerta_tipo = 'bad';
            }
        }
    }

    // SALIDA SIMPLE: usuario + producto escrito + cantidad. Descuenta stock.
    if ($accion === 'salida_stock') {
        $rut = trim((string)($_POST['rut_usuario'] ?? ''));
        $producto = trim((string)($_POST['producto'] ?? ''));
        $cantidad = max(1, (int)($_POST['cantidad'] ?? 1));
        $fecha = date('Y-m-d');

        if ($rut === '' || $producto === '') {
            $alerta = 'Debes seleccionar usuario y escribir producto.';
            $alerta_tipo = 'bad';
        } else {
            try {
                $stmtU = $pdo->prepare("SELECT rut, nombre FROM usuarios WHERE rut = ? LIMIT 1");
                $stmtU->execute([$rut]);
                $user = $stmtU->fetch(PDO::FETCH_ASSOC);

                $producto = limpiarProductoBodega($producto);
                $item = buscarItemBodega($pdo, $producto);

                if (!$user) {
                    $alerta = 'No se encontró el usuario seleccionado.';
                    $alerta_tipo = 'bad';
                } elseif (!$item) {
                    $alerta = 'El producto escrito no existe en stock. Primero ingrésalo en Entrada de stock.';
                    $alerta_tipo = 'bad';
                } elseif ((int)$item['stock_actual'] < $cantidad) {
                    $alerta = 'No hay stock suficiente. Disponible: ' . (int)$item['stock_actual'];
                    $alerta_tipo = 'bad';
                } else {
                    $pdo->beginTransaction();
                    $pdo->prepare("INSERT INTO bodega_asignaciones (item_id, rut_usuario, nombre_usuario, cantidad, fecha_asignacion, comentario) VALUES (?, ?, ?, ?, ?, 'Entrega a usuario')")
                        ->execute([(int)$item['id'], $rut, $user['nombre'], $cantidad, $fecha]);
                    $pdo->prepare("UPDATE bodega_items SET stock_actual = stock_actual - ? WHERE id = ?")
                        ->execute([$cantidad, (int)$item['id']]);
                    $pdo->commit();
                    $alerta = 'Salida registrada. Se descontaron ' . $cantidad . ' unidad(es) de ' . $item['nombre'] . '.';
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $alerta = 'Error al entregar producto: ' . $e->getMessage();
                $alerta_tipo = 'bad';
            }
        }
    }
}

$items = [];
$usuarios = [];
$entradas = [];
$salidas = [];

try {
    $items = $pdo->query("SELECT * FROM bodega_items ORDER BY nombre ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $items = []; }

$items_con_stock = array_values(array_filter($items, function($i) {
    return (int)($i['stock_actual'] ?? 0) > 0;
}));

try {
    $usuarios = $pdo->query("SELECT rut, nombre, sucursal FROM usuarios WHERE nombre IS NOT NULL AND TRIM(nombre) <> '' AND (bloqueado IS NULL OR TRIM(bloqueado) = '' OR LOWER(TRIM(bloqueado)) IN ('no','0','activo')) ORDER BY nombre ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $usuarios = []; }

try {
    // La columna ENTRADA muestra lo que queda disponible actualmente.
    // Si un producto se entrega y su stock llega a 0, desaparece de esta columna.
    $entradas = $pdo->query("
        SELECT
            id AS item_id,
            nombre AS item_nombre,
            stock_actual AS cantidad,
            COALESCE(actualizado_en, creado_en, NOW()) AS fecha_compra
        FROM bodega_items
        WHERE stock_actual > 0
        ORDER BY nombre ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $entradas = []; }

try {
    $salidas = $pdo->query("SELECT a.*, i.nombre AS item_nombre FROM bodega_asignaciones a JOIN bodega_items i ON i.id = a.item_id ORDER BY a.fecha_asignacion DESC, a.id DESC LIMIT 80")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $salidas = []; }

$total_productos = count($items);
$total_unidades = 0;
$bajo_stock = 0;
foreach ($items as $i) {
    $total_unidades += (int)($i['stock_actual'] ?? 0);
    $min = (int)($i['stock_minimo'] ?? 0);
    if ($min > 0 && (int)($i['stock_actual'] ?? 0) <= $min) $bajo_stock++;
}
$total_salidas_mes = 0;
foreach ($salidas as $s) {
    if (date('Y-m', strtotime($s['fecha_asignacion'] ?? '')) === date('Y-m')) $total_salidas_mes += (int)$s['cantidad'];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Bodega e Insumos - Soporte IT</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/estilos.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <style>
        :root{--black:#111;--yellow:#ffc107;--green:#22c55e;--red:#dc3545;--bg:#f1f3f6;--line:#e5e7eb;}
        *{box-sizing:border-box;}
        body{margin:0;background:var(--bg);color:#111;overflow:hidden;}
        .main-content{height:100vh;overflow:hidden;background:var(--bg);display:flex;flex-direction:column;}
        .topbar{height:78px;background:#fff;border-bottom:1px solid #ddd;display:flex;align-items:center;justify-content:space-between;padding:0 32px;flex:0 0 auto;}
        .topbar h1{margin:0;font-size:26px;font-weight:900;letter-spacing:.2px;}
        .topbar p{margin:5px 0 0;color:#555;font-size:13px;font-weight:700;}
        .btn-dash{height:38px;border:1px solid #ddd;border-radius:999px;background:#fff;color:#111;font-weight:900;text-transform:uppercase;padding:0 16px;text-decoration:none;display:flex;align-items:center;gap:8px;font-size:11px;}
        .content{height:calc(100vh - 78px);overflow-y:auto;padding:24px 32px 42px;}
        .alerta{position:fixed;top:18px;left:50%;transform:translateX(-50%);z-index:9999;background:#fff;border:2px solid #111;border-left:8px solid var(--green);border-radius:12px;padding:13px 22px;font-weight:900;box-shadow:0 16px 35px rgba(0,0,0,.2);}
        .alerta.bad{border-left-color:var(--red);}
        .summary{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;margin-bottom:18px;}
        .summary-card{background:#fff;border:1px solid #e8e8e8;border-left:4px solid var(--yellow);border-radius:14px;padding:16px 18px;min-height:78px;box-shadow:0 6px 18px rgba(0,0,0,.04);}
        .summary-card b{display:block;font-size:24px;font-weight:900;line-height:1;}
        .summary-card span{display:block;margin-top:8px;font-size:11px;color:#555;font-weight:900;text-transform:uppercase;}
        .forms-grid{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:18px;align-items:stretch;}
        .form-panel{background:#111;color:#fff;border-top:5px solid var(--yellow);border-radius:16px;padding:18px 20px;box-shadow:0 8px 22px rgba(0,0,0,.14);}
        .form-panel h2{margin:0 0 16px;font-size:18px;font-weight:900;text-transform:uppercase;display:flex;align-items:center;gap:9px;}
        .form-row{display:grid;grid-template-columns:minmax(0,1fr) 100px auto;gap:10px;align-items:end;}
        .form-row.salida{grid-template-columns:minmax(220px,.9fr) minmax(0,1fr) 95px auto;}
        label{display:block;font-size:10px;font-weight:900;text-transform:uppercase;color:var(--yellow);margin-bottom:7px;letter-spacing:.4px;}
        .form-control{width:100%;height:44px;border:0;border-radius:9px;padding:0 13px;font-weight:800;outline:none;background:#fff;color:#111;}
        .select2-container--default .select2-selection--single{height:44px!important;border-radius:9px!important;border:0!important;display:flex!important;align-items:center!important;font-weight:800!important;}
        .select2-container--default .select2-selection--single .select2-selection__rendered{font-weight:800!important;color:#111!important;}
        .btn-main{height:44px;border:0;border-radius:9px;background:var(--yellow);color:#111;font-weight:900;text-transform:uppercase;padding:0 22px;cursor:pointer;white-space:nowrap;}
        .hint{margin:12px 0 0;color:#f4f4f4;font-size:11px;font-weight:700;line-height:1.35;}
        .stock-panel,.mov-panel{background:#fff;border:1px solid #e7e7e7;border-radius:16px;box-shadow:0 6px 18px rgba(0,0,0,.04);overflow:hidden;margin-bottom:18px;}
        .panel-head{height:58px;padding:0 18px;border-bottom:1px solid #eee;display:flex;align-items:center;justify-content:space-between;gap:12px;}
        .panel-head h2{margin:0;font-size:16px;font-weight:900;text-transform:uppercase;display:flex;align-items:center;gap:8px;}
        .stock-list{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;padding:16px 18px;}
        .stock-item{border:1px solid #eee;border-radius:12px;padding:12px;background:#fff;display:flex;align-items:center;justify-content:space-between;gap:12px;min-height:60px;}
        .stock-item b{font-size:13px;font-weight:900;display:block;line-height:1.15;}
        .stock-item small{font-size:10px;color:#777;font-weight:800;text-transform:uppercase;}
        .stock-num{font-size:19px;font-weight:900;min-width:38px;text-align:right;}
        .stock-num.low{color:var(--red);}
        .mov-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px;padding:16px 18px;}
        .mov-col{border:2px solid #111;border-radius:10px;min-height:280px;background:linear-gradient(#fff,#fff),repeating-linear-gradient(0deg,transparent 0,transparent 34px,#f1f1f1 35px);background-blend-mode:normal;overflow:hidden;}
        .mov-title{height:48px;border-bottom:2px solid #111;background:#fafafa;display:flex;align-items:center;justify-content:space-between;padding:0 14px;font-weight:900;text-transform:uppercase;}
        .mov-title .count{width:30px;height:26px;border-radius:999px;background:#111;color:var(--yellow);display:flex;align-items:center;justify-content:center;font-size:12px;}
        .mov-title.entrada{border-top:5px solid var(--green);}
        .mov-title.salida{border-top:5px solid var(--yellow);}
        .mov-body{padding:10px 12px;display:grid;gap:8px;}
        .mov-item{background:#fff;border:1px solid #e5e5e5;border-radius:10px;padding:10px 11px;display:grid;grid-template-columns:1fr auto;gap:10px;align-items:center;box-shadow:0 2px 8px rgba(0,0,0,.03);}
        .mov-item b{display:block;font-size:13px;font-weight:900;line-height:1.18;}
        .mov-item small{display:block;margin-top:3px;font-size:10.5px;color:#666;font-weight:800;}
        .qty{background:#111;color:var(--yellow);border-radius:7px;padding:5px 8px;font-weight:900;font-size:12px;}
        .empty{height:210px;display:flex;align-items:center;justify-content:center;text-align:center;color:#999;font-weight:900;font-size:13px;}
        @media(max-width:1250px){.forms-grid,.mov-grid{grid-template-columns:1fr}.form-row,.form-row.salida{grid-template-columns:1fr}.stock-list{grid-template-columns:1fr 1fr}.content{height:auto}.main-content{height:auto;overflow:visible}body{overflow:auto}}
        @media(max-width:720px){.topbar{height:auto;align-items:flex-start;flex-direction:column;padding:18px}.content{padding:18px}.summary{grid-template-columns:1fr 1fr}.stock-list{grid-template-columns:1fr}}
    </style>
</head>
<body>
<?php include 'sidebar.php'; ?>
<div class="main-content">
    <div class="topbar">
        <div>
            <h1>Gestión de Bodega e Insumos</h1>
            <p>Ingreso simple de stock, entrega a usuarios y movimiento de bodega.</p>
        </div>
        <a class="btn-dash" href="index.php"><i class="fas fa-chart-line"></i> Dashboard</a>
    </div>

    <div class="content">
        <?php if($alerta): ?>
            <div class="alerta <?= $alerta_tipo === 'bad' ? 'bad' : '' ?>"><?= h($alerta) ?></div>
        <?php endif; ?>

        <datalist id="productosTodosBodega">
            <?php foreach($items as $i): ?>
                <option value="<?= h($i['nombre']) ?>"></option>
            <?php endforeach; ?>
        </datalist>
        <datalist id="productosConStockBodega">
            <?php foreach($items_con_stock as $i): ?>
                <option value="<?= h($i['nombre']) ?>">Stock: <?= nfmt($i['stock_actual']) ?></option>
            <?php endforeach; ?>
        </datalist>

        <div class="summary">
            <div class="summary-card"><b><?= nfmt($total_productos) ?></b><span>Productos registrados</span></div>
            <div class="summary-card"><b><?= nfmt($total_unidades) ?></b><span>Unidades disponibles</span></div>
            <div class="summary-card"><b><?= nfmt($bajo_stock) ?></b><span>Bajo stock mínimo</span></div>
            <div class="summary-card"><b><?= nfmt($total_salidas_mes) ?></b><span>Entregadas este mes</span></div>
        </div>

        <div class="forms-grid">
            <form method="POST" class="form-panel">
                <input type="hidden" name="accion" value="entrada_stock">
                <h2><i class="fas fa-cart-plus"></i> Entrada de stock</h2>
                <div class="form-row">
                    <div>
                        <label>Producto</label>
                        <input type="text" name="producto" class="form-control" list="productosTodosBodega" placeholder="Ej: Teclado USB, mouse, cargador..." required>
                    </div>
                    <div>
                        <label>Cantidad</label>
                        <input type="number" name="cantidad" class="form-control" value="1" min="1" required>
                    </div>
                    <button type="submit" class="btn-main"><i class="fas fa-plus"></i> Sumar</button>
                </div>
                <div class="hint">Escribe el producto y la cantidad. Si no existe, se crea automáticamente. Si ya existe, solo suma stock.</div>
            </form>

            <form method="POST" class="form-panel">
                <input type="hidden" name="accion" value="salida_stock">
                <h2><i class="fas fa-paper-plane"></i> Entrega a usuario</h2>
                <div class="form-row salida">
                    <div>
                        <label>Usuario</label>
                        <select name="rut_usuario" class="select2" required>
                            <option value="">-- Buscar colaborador activo --</option>
                            <?php foreach($usuarios as $u): ?>
                                <option value="<?= h($u['rut']) ?>"><?= h($u['nombre']) ?><?= trim((string)($u['sucursal'] ?? '')) !== '' ? ' · ' . h($u['sucursal']) : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label>Producto</label>
                        <input type="text" name="producto" class="form-control" list="productosConStockBodega" placeholder="Busca o escribe producto" required>
                    </div>
                    <div>
                        <label>Cantidad</label>
                        <input type="number" name="cantidad" class="form-control" value="1" min="1" required>
                    </div>
                    <button type="submit" class="btn-main"><i class="fas fa-check"></i> Entregar</button>
                </div>
                <div class="hint">En producto te aparecerán sugerencias de lo que tiene stock. La salida queda guardada y descuenta automáticamente.</div>
            </form>
        </div>

        <div class="stock-panel">
            <div class="panel-head"><h2><i class="fas fa-list-check"></i> Stock disponible</h2><span style="font-size:11px;font-weight:900;color:#777;text-transform:uppercase;">Listado simple</span></div>
            <?php if (!$items_con_stock): ?>
                <div class="empty">Todavía no hay stock disponible. Ingresa productos desde Entrada de stock.</div>
            <?php else: ?>
                <div class="stock-list">
                    <?php foreach($items_con_stock as $i): $low = ((int)$i['stock_minimo'] > 0 && (int)$i['stock_actual'] <= (int)$i['stock_minimo']); ?>
                        <div class="stock-item">
                            <div><b><?= h($i['nombre']) ?></b><small><?= h($i['categoria'] ?: 'Insumo') ?></small></div>
                            <div class="stock-num <?= $low ? 'low' : '' ?>"><?= nfmt($i['stock_actual']) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="mov-panel">
            <div class="panel-head"><h2><i class="fas fa-table-columns"></i> Movimiento de bodega</h2><span style="font-size:11px;font-weight:900;color:#777;text-transform:uppercase;">Disponible / salida</span></div>
            <div class="mov-grid">
                <div class="mov-col">
                    <div class="mov-title entrada"><span><i class="fas fa-arrow-down"></i> Entrada disponible</span><span class="count"><?= count($entradas) ?></span></div>
                    <div class="mov-body">
                        <?php if (!$entradas): ?>
                            <div class="empty">Sin stock disponible actualmente.</div>
                        <?php else: ?>
                            <?php foreach($entradas as $e): ?>
                                <div class="mov-item"><div><b><?= h($e['item_nombre']) ?></b><small>Disponible ahora</small></div><span class="qty"><?= nfmt($e['cantidad']) ?></span></div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="mov-col">
                    <div class="mov-title salida"><span><i class="fas fa-arrow-up"></i> Salida</span><span class="count"><?= count($salidas) ?></span></div>
                    <div class="mov-body">
                        <?php if (!$salidas): ?>
                            <div class="empty">Sin salidas registradas todavía.</div>
                        <?php else: ?>
                            <?php foreach($salidas as $s): ?>
                                <div class="mov-item"><div><b><?= h($s['item_nombre']) ?></b><small><?= h($s['nombre_usuario']) ?> · <?= h(date('d-m-Y', strtotime($s['fecha_asignacion']))) ?></small></div><span class="qty">-<?= nfmt($s['cantidad']) ?></span></div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
$(document).ready(function(){
    $('.select2').select2({width:'100%'});
    setTimeout(function(){ $('.alerta').fadeOut(); }, 4500);
});
</script>
</body>
</html>
