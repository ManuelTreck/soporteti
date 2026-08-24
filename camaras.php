<?php
require 'conexion.php';
require 'auth.php';

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function textoCamara($valor, int $max): string {
    $valor = trim((string)($valor ?? ''));
    return function_exists('mb_substr') ? mb_substr($valor, 0, $max, 'UTF-8') : substr($valor, 0, $max);
}

function claveCredencialCamara() {
    $raw = getenv('CAMARAS_SECRET_KEY');
    if (!$raw) $raw = 'CAMBIAR_ESTA_CLAVE_LOCAL_TRECK_CAMARAS_2026';
    return hash('sha256', $raw, true);
}

function cifrarClaveCamara($texto) {
    $texto = (string)($texto ?? '');
    if ($texto === '') return '';
    $iv = random_bytes(16);
    $cipher = openssl_encrypt($texto, 'AES-256-CBC', claveCredencialCamara(), OPENSSL_RAW_DATA, $iv);
    if ($cipher === false) return '';
    return base64_encode($iv) . '::' . base64_encode($cipher);
}

function descifrarClaveCamara($textoCifrado) {
    $textoCifrado = trim((string)($textoCifrado ?? ''));
    if ($textoCifrado === '' || strpos($textoCifrado, '::') === false) return '';

    [$ivB64, $cipherB64] = explode('::', $textoCifrado, 2);
    $iv = base64_decode($ivB64, true);
    $cipher = base64_decode($cipherB64, true);

    if ($iv === false || $cipher === false || strlen($iv) !== 16) return '';

    $plain = openssl_decrypt($cipher, 'AES-256-CBC', claveCredencialCamara(), OPENSSL_RAW_DATA, $iv);
    return $plain === false ? '' : $plain;
}

function asegurarTablaCamaras(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS camaras_seguridad (
            id INT AUTO_INCREMENT PRIMARY KEY,
            nombre VARCHAR(160) NOT NULL,
            sucursal VARCHAR(150) DEFAULT NULL,
            ubicacion VARCHAR(180) DEFAULT NULL,
            ip_url VARCHAR(255) DEFAULT NULL,
            puerto VARCHAR(30) DEFAULT NULL,
            canal VARCHAR(80) DEFAULT NULL,
            marca_modelo VARCHAR(160) DEFAULT NULL,
            tipo_equipo VARCHAR(80) DEFAULT NULL,
            usuario_acceso VARCHAR(160) DEFAULT NULL,
            clave_enc TEXT DEFAULT NULL,
            estado VARCHAR(30) NOT NULL DEFAULT 'Activa',
            notas TEXT DEFAULT NULL,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            actualizado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_nombre (nombre),
            KEY idx_marca (marca_modelo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $alteraciones = [
        "ALTER TABLE camaras_seguridad ADD COLUMN marca_modelo VARCHAR(160) DEFAULT NULL AFTER canal",
        "ALTER TABLE camaras_seguridad ADD COLUMN clave_enc TEXT DEFAULT NULL AFTER usuario_acceso",
        // Comentario por cámara (cómo se entra, particularidades, etc.).
        "ALTER TABLE camaras_seguridad ADD COLUMN comentario VARCHAR(255) DEFAULT NULL AFTER estado"
    ];

    foreach ($alteraciones as $sql) {
        try { $pdo->exec($sql); } catch (Throwable $e) {}
    }

    /* Columnas que el usuario agrega a la planilla. El valor de cada una queda
       en el campo notas de la cámara, como JSON con el id de la columna. */
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS camaras_columnas (
            id INT AUTO_INCREMENT PRIMARY KEY,
            nombre VARCHAR(60) NOT NULL,
            orden INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/* Los valores de las columnas agregadas viven en notas, como JSON. */
function extrasCamara($notas) {
    $datos = json_decode((string)($notas ?? ''), true);
    return is_array($datos) ? $datos : [];
}

try {
    asegurarTablaCamaras($pdo);
} catch (Throwable $e) {
    die('Error preparando modulo de camaras: ' . h($e->getMessage()));
}

$mensaje = '';
$tipoMensaje = 'ok';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bloquearSiNoAdmin();
    $accion = $_POST['accion'] ?? '';

    /*
       Una cámara a la vez, desde el maestro de la izquierda. La planilla
       completa (guardar_planilla, más abajo) se deja como está porque es la que
       usa la ventana que se abre desde la vista de sucursal.
    */
    if ($accion === 'guardar_camara') {
        $id = (int)($_POST['id'] ?? 0);
        $datos = [
            'nombre'         => textoCamara($_POST['nombre'] ?? '', 160),
            'marca_modelo'   => textoCamara($_POST['marca_modelo'] ?? '', 160),
            'tipo_equipo'    => textoCamara($_POST['tipo_equipo'] ?? '', 120),
            'sucursal'       => textoCamara($_POST['sucursal'] ?? '', 150),
            'ubicacion'      => textoCamara($_POST['ubicacion'] ?? '', 180),
            'ip_url'         => textoCamara($_POST['ip_url'] ?? '', 255),
            'estado'         => textoCamara($_POST['estado'] ?? '', 60),
            /* Estos dos ya existían en la tabla pero no se editaban en ninguna
               pantalla: el acceso de la app EZVIZ vive en el comentario. */
            'usuario_acceso' => textoCamara($_POST['usuario_acceso'] ?? '', 120),
            'comentario'     => textoCamara($_POST['comentario'] ?? '', 255),
        ];
        $clave = trim((string)($_POST['clave'] ?? ''));

        /* Los valores de las columnas que agregó el usuario. */
        $extras = [];
        foreach ((is_array($_POST['extra'] ?? null) ? $_POST['extra'] : []) as $idCol => $valorCol) {
            $valorCol = textoCamara($valorCol, 255);
            if ((int)$idCol > 0 && $valorCol !== '') $extras['c' . (int)$idCol] = $valorCol;
        }
        $datos['notas'] = $extras ? json_encode($extras, JSON_UNESCAPED_UNICODE) : '';

        try {
            if ($datos['nombre'] === '' && $datos['marca_modelo'] === '') {
                throw new RuntimeException('Una cámara necesita al menos nombre o marca.');
            }

            if ($id > 0) {
                /* La clave solo se reescribe si cambió, para no volver a cifrar
                   lo mismo en cada guardado. */
                $st = $pdo->prepare("SELECT clave_enc FROM camaras_seguridad WHERE id = ? LIMIT 1");
                $st->execute([$id]);
                $claveVieja = descifrarClaveCamara((string)$st->fetchColumn());

                $sets = [];
                $valores = [];
                foreach ($datos as $campo => $valor) {
                    $sets[] = "$campo = ?";
                    $valores[] = $valor !== '' ? $valor : null;
                }
                if ($clave !== $claveVieja) {
                    $sets[] = 'clave_enc = ?';
                    $valores[] = $clave !== '' ? cifrarClaveCamara($clave) : null;
                }
                $valores[] = $id;
                $pdo->prepare("UPDATE camaras_seguridad SET " . implode(', ', $sets) . " WHERE id = ?")->execute($valores);
                $aviso = 'Cámara guardada: ' . ($datos['nombre'] !== '' ? $datos['nombre'] : 'sin nombre');
            } else {
                $cols = array_keys($datos);
                $cols[] = 'clave_enc';
                $valores = array_map(fn($v) => $v !== '' ? $v : null, array_values($datos));
                $valores[] = $clave !== '' ? cifrarClaveCamara($clave) : null;
                $marcas = implode(', ', array_fill(0, count($cols), '?'));
                $pdo->prepare("INSERT INTO camaras_seguridad (" . implode(', ', $cols) . ") VALUES ($marcas)")->execute($valores);
                $aviso = 'Cámara creada: ' . ($datos['nombre'] !== '' ? $datos['nombre'] : 'sin nombre');
            }

            header('Location: camaras.php?aviso=' . rawurlencode($aviso));
            exit;
        } catch (Throwable $e) {
            $mensaje = 'Error al guardar: ' . $e->getMessage();
            $tipoMensaje = 'bad';
        }
    }

    /* Borrar la cámara cargada en el maestro: pasa por la papelera, igual que
       las que se sacan de la planilla. */
    if ($accion === 'eliminar_camara') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            if ($id <= 0) throw new RuntimeException('No hay una cámara seleccionada.');
            require_once 'papelera_lib.php';
            $st = $pdo->prepare("SELECT nombre, sucursal FROM camaras_seguridad WHERE id = ? LIMIT 1");
            $st->execute([$id]);
            $datosCam = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            enviarAPapelera($pdo, 'camaras', 'camaras_seguridad', $id,
                (string)($datosCam['nombre'] ?? 'Cámara'), (string)($datosCam['sucursal'] ?? ''));

            header('Location: camaras.php?aviso=' . rawurlencode('Cámara enviada a la papelera: ' . ($datosCam['nombre'] ?? 'sin nombre')));
            exit;
        } catch (Throwable $e) {
            $mensaje = 'Error al eliminar: ' . $e->getMessage();
            $tipoMensaje = 'bad';
        }
    }

    /* La planilla se guarda completa: cada fila con id se actualiza, las nuevas
       se insertan y las que se sacaron con el basurero se borran. */
    if ($accion === 'guardar_planilla') {
        $filas = is_array($_POST['cam'] ?? null) ? $_POST['cam'] : [];
        $borrar = array_values(array_filter(array_map('intval', explode(',', (string)($_POST['eliminar_ids'] ?? '')))));
        $nuevas = 0;
        $editadas = 0;
        $borradas = 0;

        try {
            /* Red de seguridad: nunca se borra una cámara que viene en la
               planilla. Si está a la vista es porque no se sacó. */
            $presentes = [];
            foreach ($filas as $filaChk) {
                if (is_array($filaChk) && (int)($filaChk['id'] ?? 0) > 0) $presentes[] = (int)$filaChk['id'];
            }
            $borrar = array_values(array_diff($borrar, $presentes));
            if ($borrar) {
                /* No se borran de inmediato: pasan a la papelera y se pueden
                   recuperar durante 30 días. */
                require_once 'papelera_lib.php';
                foreach ($borrar as $idCamBorrar) {
                    $stCamB = $pdo->prepare("SELECT nombre, sucursal FROM camaras_seguridad WHERE id = ? LIMIT 1");
                    $stCamB->execute([$idCamBorrar]);
                    $datosCamB = $stCamB->fetch(PDO::FETCH_ASSOC) ?: [];
                    if (enviarAPapelera($pdo, 'camaras', 'camaras_seguridad', (int)$idCamBorrar,
                            (string)($datosCamB['nombre'] ?? 'Cámara'), (string)($datosCamB['sucursal'] ?? ''))) {
                        $borradas++;
                    }
                }
            }

            /* Columnas agregadas: se guardan los nombres y se resuelven los ids
               nuevos, para saber dónde va el valor de cada fila. */
            $columnasPost = is_array($_POST['columnas'] ?? null) ? $_POST['columnas'] : [];
            $borrarCols = array_values(array_filter(array_map('intval', explode(',', (string)($_POST['eliminar_columnas'] ?? '')))));
            if ($borrarCols) {
                $marcasCol = implode(',', array_fill(0, count($borrarCols), '?'));
                $pdo->prepare("DELETE FROM camaras_columnas WHERE id IN ($marcasCol)")->execute($borrarCols);
            }
            $mapaColumnas = [];   // clave del formulario => id real
            $ordenCol = 0;
            foreach ($columnasPost as $claveCol => $nombreCol) {
                $nombreCol = textoCamara($nombreCol, 60);
                $ordenCol++;
                if ($nombreCol === '') continue;
                if (ctype_digit((string)$claveCol)) {
                    $pdo->prepare("UPDATE camaras_columnas SET nombre = ?, orden = ? WHERE id = ?")
                        ->execute([$nombreCol, $ordenCol, (int)$claveCol]);
                    $mapaColumnas[$claveCol] = (int)$claveCol;
                } else {
                    $pdo->prepare("INSERT INTO camaras_columnas (nombre, orden) VALUES (?, ?)")->execute([$nombreCol, $ordenCol]);
                    $mapaColumnas[$claveCol] = (int)$pdo->lastInsertId();
                }
            }

            foreach (array_slice($filas, 0, 300) as $fila) {
                if (!is_array($fila)) continue;
                $id = (int)($fila['id'] ?? 0);
                $datos = [
                    'nombre' => textoCamara($fila['nombre'] ?? '', 160),
                    'marca_modelo' => textoCamara($fila['marca_modelo'] ?? '', 160),
                    'tipo_equipo' => textoCamara($fila['tipo_equipo'] ?? '', 120),
                    'sucursal' => textoCamara($fila['sucursal'] ?? '', 150),
                    'ubicacion' => textoCamara($fila['ubicacion'] ?? '', 180),
                    'ip_url' => textoCamara($fila['ip_url'] ?? '', 255),
                    'estado' => textoCamara($fila['estado'] ?? '', 60),
                ];
                $clave = trim((string)($fila['clave'] ?? ''));

                /* Valores de las columnas agregadas, guardados por id de columna. */
                $extras = [];
                foreach ((is_array($fila['extra'] ?? null) ? $fila['extra'] : []) as $claveCol => $valorCol) {
                    $idCol = $mapaColumnas[$claveCol] ?? null;
                    $valorCol = textoCamara($valorCol, 255);
                    if ($idCol !== null && $valorCol !== '') $extras['c' . $idCol] = $valorCol;
                }
                $datos['notas'] = $extras ? json_encode($extras, JSON_UNESCAPED_UNICODE) : '';

                /* Una fila sin nombre ni marca no es una cámara. */
                if ($id <= 0 && $datos['nombre'] === '' && $datos['marca_modelo'] === '') continue;

                if ($id > 0) {
                    /* La clave solo se reescribe si cambió, para no volver a
                       cifrar lo mismo en cada guardado. */
                    $st = $pdo->prepare("SELECT clave_enc FROM camaras_seguridad WHERE id = ? LIMIT 1");
                    $st->execute([$id]);
                    $claveVieja = descifrarClaveCamara((string)$st->fetchColumn());

                    $sets = [];
                    $valores = [];
                    foreach ($datos as $campo => $valor) {
                        $sets[] = "$campo = ?";
                        $valores[] = $valor !== '' ? $valor : null;
                    }
                    if ($clave !== $claveVieja) {
                        $sets[] = 'clave_enc = ?';
                        $valores[] = $clave !== '' ? cifrarClaveCamara($clave) : null;
                    }
                    $valores[] = $id;
                    $pdo->prepare("UPDATE camaras_seguridad SET " . implode(', ', $sets) . " WHERE id = ?")->execute($valores);
                    $editadas++;
                } else {
                    $cols = array_keys($datos);
                    $cols[] = 'clave_enc';
                    $valores = array_map(fn($v) => $v !== '' ? $v : null, array_values($datos));
                    $valores[] = $clave !== '' ? cifrarClaveCamara($clave) : null;
                    $marcas = implode(', ', array_fill(0, count($cols), '?'));
                    $pdo->prepare("INSERT INTO camaras_seguridad (" . implode(', ', $cols) . ") VALUES ($marcas)")->execute($valores);
                    $nuevas++;
                }
            }

            /* Siempre se redirige después de guardar: si la página quedara en un
               POST, cualquier recarga (F5) volvería a mandar la planilla entera
               con el estado que tuviera el navegador guardado. */
            if (($_POST['embed'] ?? '') === '1') {
                $destino = 'camaras.php?embed=1&guardado=1';
                $sucEmbed = trim((string)($_POST['sucursal_filtro'] ?? ''));
                if ($sucEmbed !== '') $destino .= '&sucursal=' . rawurlencode($sucEmbed);
            } else {
                $destino = 'camaras.php?ok=1&n=' . (int)$nuevas . '&e=' . (int)$editadas . '&b=' . (int)$borradas;
            }
            header('Location: ' . $destino);
            exit;
        } catch (Throwable $e) {
            $mensaje = 'Error al guardar: ' . $e->getMessage();
            $tipoMensaje = 'bad';
        }
    }
}

/* Resultado del guardado, que viene en la URL después de redirigir. */
if (isset($_GET['ok'])) {
    $partesOk = [];
    if ((int)($_GET['n'] ?? 0) > 0) $partesOk[] = (int)$_GET['n'] . ' nueva(s)';
    if ((int)($_GET['e'] ?? 0) > 0) $partesOk[] = (int)$_GET['e'] . ' actualizada(s)';
    if ((int)($_GET['b'] ?? 0) > 0) $partesOk[] = (int)$_GET['b'] . ' eliminada(s)';
    $mensaje = $partesOk ? ('Planilla guardada: ' . implode(', ', $partesOk) . '.') : 'No hubo cambios que guardar.';
}

/* Aviso de guardar o eliminar una cámara desde el maestro. */
if (isset($_GET['aviso']) && trim((string)$_GET['aviso']) !== '') {
    $mensaje = (string)$_GET['aviso'];
    $tipoMensaje = 'ok';
}

$q = trim((string)($_GET['q'] ?? ''));
/* Se puede llegar desde la vista de sucursal con el lápiz de una credencial:
   se abre esa cámara y queda el botón para volver. */
$editar_camara_get = trim((string)($_GET['editar'] ?? ''));
$volver_sucursal_cam = trim((string)($_GET['volver'] ?? ''));
/* Con &embed=1 se muestra solo la planilla, para abrirla en una ventana encima
   de la vista de sucursal. Se ve el maestro completo; &sucursal=X solo define
   con qué sucursal nacen las cámaras que se agreguen desde ahí. */
$embed_camara = (($_POST['embed'] ?? ($_GET['embed'] ?? '')) === '1');
$sucursal_camara = trim((string)($_POST['sucursal_filtro'] ?? ($_GET['sucursal'] ?? '')));
$camara_guardada_embed = isset($_GET['guardado']);
$where = [];
$params = [];

if ($q !== '') {
    $where[] = "(marca_modelo LIKE ? OR nombre LIKE ?)";
    $like = '%' . $q . '%';
    $params[] = $like;
    $params[] = $like;
}


$sqlWhere = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
$stmt = $pdo->prepare("SELECT * FROM camaras_seguridad $sqlWhere ORDER BY marca_modelo ASC, nombre ASC, id DESC");
$stmt->execute($params);
$camaras = $stmt->fetchAll(PDO::FETCH_ASSOC);
$puedeEditar = esAdmin();

/* Sucursales para el desplegable de cada fila: las del maestro, en su orden de
   norte a sur. En los datos la casa matriz se llama "Casa Matriz", no
   "Santiago", que es como quedó escrita en esa tabla. */
$sucursalesCamara = [];
try {
    foreach ($pdo->query("SELECT nombre FROM sucursales ORDER BY orden, nombre") as $filaSucCam) {
        $nomSucCam = trim((string)$filaSucCam['nombre']);
        if ($nomSucCam === '') continue;
        if (strcasecmp($nomSucCam, 'Santiago') === 0) $nomSucCam = 'Casa Matriz';
        if (!in_array($nomSucCam, $sucursalesCamara, true)) $sucursalesCamara[] = $nomSucCam;
    }
} catch (Throwable $e) {
    // Sin maestro de sucursales el campo queda solo con lo que ya tengan.
}
/* Si alguna cámara tiene una sucursal que no está en el maestro, se agrega para
   no perderla al guardar. */
foreach ($camaras as $camSuc) {
    $nomSucCam = trim((string)($camSuc['sucursal'] ?? ''));
    if ($nomSucCam !== '' && !in_array($nomSucCam, $sucursalesCamara, true)) $sucursalesCamara[] = $nomSucCam;
}

/* Columnas que se agregaron a la planilla. */
$columnasCamara = [];
try {
    foreach ($pdo->query("SELECT id, nombre FROM camaras_columnas ORDER BY orden, id") as $filaCol) {
        $columnasCamara[] = ['id' => (int)$filaCol['id'], 'nombre' => (string)$filaCol['nombre']];
    }
} catch (Throwable $e) {
    // Sin la tabla, la planilla queda con las columnas fijas.
}

/* Anchos de la planilla: las 8 columnas fijas, las agregadas y el basurero. */
$gridCamara = 'minmax(104px,1.2fr) minmax(96px,1fr) minmax(92px,1fr) minmax(104px,1.1fr) minmax(96px,1fr) minmax(120px,1.3fr) minmax(96px,1fr) minmax(96px,1fr)'
    . str_repeat(' minmax(88px,1fr)', count($columnasCamara)) . ' 34px';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Camaras - Soporte IT</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/estilos.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root{--yellow:#ffc107;--black:#111;--bg:#f4f5f7;--line:#e5e7eb;--green:#16a34a;--red:#dc3545;}
        *{box-sizing:border-box}
        body{margin:0;background:var(--bg);color:#111;font-family:Arial,Helvetica,sans-serif;overflow:hidden}
        .main-content{height:100vh;background:var(--bg);display:flex;flex-direction:column}
        .content{height:100vh;overflow-y:auto;padding:24px 32px 42px}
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
        .btn{height:38px;border:0;border-radius:8px;padding:0 13px;font-weight:900;text-transform:uppercase;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:7px;font-size:11px;white-space:nowrap}
        .btn.icon-btn{width:34px;height:32px;padding:0;border-radius:7px}
        .btn.yellow{background:var(--yellow);color:#111}.btn.dark{background:#111;color:#fff}.btn.red{background:var(--red);color:#fff}.btn.gray{background:#e5e7eb;color:#111}
        .table-wrap{overflow-x:auto;overflow-y:visible}
        table{width:100%;border-collapse:collapse;min-width:760px}
        th,td{padding:13px 14px;border-bottom:1px solid #eee;text-align:left;vertical-align:middle;font-size:13px}
        th{background:#fafafa;color:#555;text-transform:uppercase;font-size:10px;font-weight:900;letter-spacing:.35px}
        td{font-weight:800;color:#222}
        tr:hover td{background:#fffdf5}
        .muted{color:#777;font-weight:700}.mono{font-family:Consolas,monospace;font-weight:900}
        .row-actions{display:flex;gap:7px;align-items:center;flex-wrap:wrap}
        .actions-col{width:58px;text-align:center}
        .actions-cell{text-align:center}
        .secret-value{display:inline-block;min-width:78px;font-family:Consolas,monospace;font-weight:900}
        .empty{padding:42px 28px;text-align:center;color:#666;font-weight:900}
        /* Planilla: una fila por cámara, compacta y editable en el mismo lugar. */
        .plan-wrap{padding:14px 18px 18px}
        .plan{border:1px solid #94a3b8;border-radius:8px;overflow-x:auto;background:#fff}
        /* Mínimos justos para que las 9 columnas quepan sin barra horizontal. */
        .plan-head,.plan-fila{display:grid;align-items:stretch}
        /* Columna agregada por el usuario: el nombre se escribe en la cabecera. */
        .plan-col-propia{display:flex;align-items:center;gap:3px;padding:3px 4px}
        .plan-col-propia input{flex:1;min-width:0;height:22px;border:1px solid #cbd5e1;border-radius:5px;background:#fff;color:#111;padding:0 5px;font:900 9px inherit;text-transform:uppercase;outline:none}
        .plan-col-propia button{width:16px;height:16px;border:0;border-radius:4px;background:#fee2e2;color:#dc2626;font-size:10px;line-height:1;cursor:pointer;flex:0 0 auto}
        .plan-col-add{height:34px;padding:0 12px;border:0;border-radius:7px;background:#111;color:var(--yellow);font-size:10px;font-weight:900;text-transform:uppercase;cursor:pointer;flex:0 0 auto}
        .plan-col-add:hover{background:#000}
        .plan-head{background:#eef2f7;border-bottom:1px solid #94a3b8;position:sticky;top:0;z-index:2}
        .plan-head span{padding:6px 8px;color:#334155;font-size:9px;font-weight:900;text-transform:uppercase;white-space:nowrap;border-right:1px solid #94a3b8}
        .plan-head span:last-child{border-right:0}
        .plan-fila{border-bottom:1px solid #94a3b8}
        .plan-fila:last-child{border-bottom:0}
        .plan-celda{min-width:0;display:flex;border-right:1px solid #94a3b8}
        .plan-celda:last-child{border-right:0;align-items:center;justify-content:center;background:#fafbfc}
        .plan-celda input,.plan-celda select{width:100%;min-width:0;height:30px;border:0;border-radius:0;background:#fff8dc;color:#111;padding:0 7px;font-size:11px;font-weight:800;font-family:inherit;outline:none}
        .plan-celda input:focus,.plan-celda select:focus{background:#fff3bf;box-shadow:inset 0 0 0 2px #f0b800}
        .plan-celda input::placeholder{color:#bcc6d3;font-weight:600}
        .plan-quitar{width:24px;height:24px;border:0;border-radius:5px;background:#fee2e2;color:#dc2626;font-size:10px;cursor:pointer}
        .plan-quitar:hover{background:#dc2626;color:#fff}
        .plan-fila.resaltada .plan-celda input,.plan-fila.resaltada .plan-celda select{background:#fff3bf}
        .plan-acciones{display:flex;align-items:center;gap:9px;margin-top:11px}
        .plan-agregar{flex:1 1 auto;height:34px;border:1px dashed #f0b800;border-radius:7px;background:#fffdf3;color:#8b6510;font-size:11px;font-weight:900;text-transform:uppercase;cursor:pointer}
        .plan-agregar:hover{background:#fff8dc}
        .plan-nota{margin:9px 0 0;font-size:10px;font-weight:800;color:#69788e}
        .modal-backdrop{position:fixed;inset:0;background:rgba(0,0,0,.58);z-index:3000;display:none;align-items:center;justify-content:center;padding:24px}
        .modal-backdrop.open{display:flex}
        .modal{width:min(640px,100%);max-height:92vh;overflow:auto;background:#fff;border-radius:8px;box-shadow:0 24px 70px rgba(0,0,0,.35)}
        .modal-head{height:58px;background:#111;color:#fff;border-top:5px solid var(--yellow);display:flex;align-items:center;justify-content:space-between;padding:0 18px}
        .modal-head h3{margin:0;font-size:16px;text-transform:uppercase;font-weight:900;display:flex;gap:9px;align-items:center}
        .modal-body{padding:18px}
        .form-grid{display:grid;grid-template-columns:1fr;gap:14px}
        .form-actions{display:flex;align-items:center;justify-content:flex-end;gap:10px;margin-top:16px}
        .form-actions .delete-btn{margin-right:auto}
        .small-note{font-size:11px;color:#666;font-weight:700;line-height:1.35;margin-top:7px}
        body.solo-lectura .admin-only{display:none!important}
        /* Modo incrustado: solo la planilla, para abrirla encima de la sucursal. */
        /* El !important es porque la hoja general fija alto y overflow en estos
           contenedores, y eso recortaba la planilla dentro de la ventana. */
        body.embed-camara{background:#fff;overflow:auto}
        body.embed-camara .main-content{height:auto!important;min-height:0!important;display:block!important;overflow:visible!important}
        body.embed-camara .content{height:auto!important;overflow:visible!important;padding:12px 14px 0}
        body.embed-camara .maestro{border:0;border-radius:0;box-shadow:none;overflow:visible!important}
        body.embed-camara .toolbar{padding:0 0 10px;border-bottom:0}
        body.embed-camara .plan-wrap{padding:0}
        /* Con muchas filas los botones quedaban fuera de la ventana: se fijan abajo. */
        body.embed-camara .plan-acciones{position:sticky;bottom:0;z-index:5;margin:0;padding:9px 0;background:#fff;border-top:1px solid var(--line)}
        body.embed-camara .plan-nota{position:sticky;bottom:0;background:#fff;padding-bottom:4px}
        @media(max-width:700px){.content{padding:16px}.maestro-head{align-items:flex-start;flex-direction:column}.filters{grid-template-columns:1fr}.btn{width:100%}}


/* =========================================================
   DOS COLUMNAS: MAESTRO FIJO Y LISTADO
   El mismo diseño de usuarios, equipos, impresoras, remotos y chips. Nada de
   esto aplica en la ventana incrustada, que sigue mostrando la planilla.
   ========================================================= */
body:not(.embed-camara) .content { height: 100vh !important; overflow: hidden !important; padding: 16px !important; }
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
.cuerpo-maestro .form-grid { flex: 0 0 auto; display: grid; grid-template-columns: 1fr; gap: 11px; }
.cuerpo-maestro .form-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.cuerpo-maestro .form-control { height: 38px; }
/* Los tres botones en una línea. Ojo: acá no se toca el display, que Eliminar
   se muestra y se esconde por estilo en línea desde el JS. */
.cuerpo-maestro .form-actions {
    position: sticky;
    bottom: 0;
    background: #fff;
    display: flex;
    flex-wrap: nowrap;
    align-items: center;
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


/* =========================================================
   LA GRILLA
   Un dato por celda, una línea por celda, filas del alto de una línea.
   ========================================================= */
#camsTable { width: 100%; table-layout: fixed; min-width: 1200px; font-size: 12px; border-collapse: collapse; }
/* Cabecera fija: va pegada en el thead completo, que es donde el sticky toma. */
#camsTable thead { position: sticky; top: 0; z-index: 6; }
#camsTable thead th {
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
#camsTable tbody tr { background: #fff; }
#camsTable tbody tr:nth-child(even) { background: #fafbfc; }
#camsTable tbody tr:hover td { background: #fff8e1; }
body.modo-admin #camsTable tbody tr { cursor: pointer; }
#camsTable tbody td {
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
#camsTable tbody td b { font-weight: 900; font-size: 12px; }
#camsTable .mono { font-family: Consolas, monospace; font-weight: 800; font-size: 11px; }
#camsTable .vacio { color: #c4cad1; font-weight: 700; }

#camsTable thead th.col-num    { width: 40px; }
#camsTable thead th.col-tipo   { width: 90px; }
#camsTable thead th.col-clave  { width: 120px; }
#camsTable thead th.col-estado { width: 110px; }
/* Solo el cuerpo: en la cabecera el "#" queda blanco como los otros rótulos. */
#camsTable tbody .col-num {
    text-align: right;
    color: #9aa3ad;
    font-weight: 700;
    background: #f4f6f8;
}
#camsTable tbody tr:hover .col-num { background: #f3e7c0; }

/* El estado, en una pastilla chica de una línea. */
.pastilla-estado {
    display: inline-block;
    padding: 1px 7px;
    border-radius: 4px;
    font-size: 9px;
    font-weight: 900;
    text-transform: uppercase;
    line-height: 15px;
    color: #fff;
    background: #6c757d;
}
.pastilla-estado.ok { background: #16a34a; }
.pastilla-estado.mala { background: var(--red); }

/* La fila que se está editando queda marcada. */
#camsTable tbody tr.fila-en-maestro td {
    background: #fff8e1;
    box-shadow: inset 0 0 0 1px var(--yellow);
}

@media (max-width: 1200px) {
    .page-dos-columnas .form-column { flex: 0 0 300px; width: 300px; max-width: 300px; }
}

/* =========================================================
   LA FICHA DE LA CÁMARA
   Lo mismo que en usuarios, equipos, impresoras, remotos y chips: el maestro fijo
   de la izquierda ya no se muestra y al apretar una fila entra este panel por la
   derecha. El formulario sigue en la página, escondido, porque de ahí sale el
   borrado.
   ========================================================= */
.page-dos-columnas .form-column { display: none !important; }
.page-dos-columnas .table-column { flex: 1 1 auto !important; width: 100% !important; max-width: none !important; }

.cam-titulo-acciones { margin-left: auto; }
.btn-nueva-camara {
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
.btn-nueva-camara:hover { background: var(--yellow); color: #111; }

.panel-camara {
    position: fixed;
    top: 0;
    right: 0;
    bottom: 0;
    width: min(760px, 56vw);
    background: #f3f5f8;
    border-left: 1px solid #d7dde5;
    box-shadow: -18px 0 40px rgba(0,0,0,.18);
    z-index: 1400;
    display: none;
    flex-direction: column;
}
.panel-camara.abierto { display: flex; }
.panel-cam-head {
    flex: 0 0 auto;
    background: #111;
    border-bottom: 3px solid var(--yellow);
    padding: 14px 18px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}
.panel-cam-quien { display: flex; align-items: center; gap: 13px; min-width: 0; }
.panel-cam-icono {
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
.panel-cam-head h2 { margin: 0; font-size: 18px; font-weight: 900; color: #fff; line-height: 1.15; }
.panel-cam-head .sub { display: block; margin-top: 3px; font-size: 11px; font-weight: 800; color: #cbd5e1; }
.cam-acciones-cabecera { display: flex; gap: 14px; margin-top: 6px; flex-wrap: wrap; }
.cam-accion-cabecera {
    background: none;
    border: 0;
    padding: 0;
    font-family: inherit;
    font-size: 11px;
    font-weight: 900;
    color: #ffd66b;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    text-decoration: none;
}
.cam-accion-cabecera:hover:not(:disabled) { color: #fff; text-decoration: underline; }
.cam-accion-cabecera.borrar { color: #ff9b9b; }
.cam-accion-cabecera:disabled { color: #6b7280; cursor: default; }
.panel-cam-cerrar { background: none; border: 0; color: #fff; font-size: 30px; line-height: 1; cursor: pointer; padding: 0 4px; }
.panel-cam-cerrar:hover { color: var(--yellow); }

#formFichaCamara { flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column; }
.panel-cam-cuerpo { flex: 1 1 auto; min-height: 0; overflow-y: auto; padding: 18px; }
.panel-cam-pie {
    flex: 0 0 auto;
    display: flex;
    gap: 9px;
    padding: 12px 18px;
    border-top: 1px solid var(--line);
    background: #fff;
}
.btn-cam-guardar,
.btn-cam-cancelar {
    height: 34px;
    border-radius: 6px;
    padding: 0 16px;
    font-family: inherit;
    font-size: 12.5px;
    font-weight: 800;
    cursor: pointer;
    white-space: nowrap;
}
.btn-cam-guardar { border: 1px solid #111; background: #111; color: var(--yellow); }
.btn-cam-guardar:hover { background: var(--yellow); border-color: var(--yellow); color: #111; }
.btn-cam-cancelar { border: 1px solid #cfd6de; background: #fff; color: #4b5563; }
.btn-cam-cancelar:hover { background: #f3f5f8; color: #111; }

.cam-grupo { background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 14px 16px; margin-bottom: 13px; }
.cam-grupo-titulo {
    margin: 0 0 12px;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .5px;
    color: #111;
    border-left: 4px solid var(--yellow);
    padding-left: 9px;
}
.cam-datos { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px 18px; }
.cam-dato { min-width: 0; }
.cam-dato.ancho { grid-column: 1 / -1; }
.cam-dato .rotulo {
    display: block;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .4px;
    color: #6b7684;
    margin-bottom: 3px;
}
.cam-dato input,
.cam-dato select {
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
.cam-dato input:focus,
.cam-dato select:focus { border-color: var(--yellow); box-shadow: 0 0 0 3px rgba(255,193,7,.18); }
.cam-dato .mono-campo { font-family: Consolas, monospace; }
.cam-pista { display: block; margin-top: 5px; font-size: 11px; font-weight: 800; color: #7c8797; line-height: 1.3; }

@media (max-width: 1100px) {
    .panel-camara { width: 100%; }
    .cam-datos { grid-template-columns: minmax(0, 1fr); }
}
    </style>
</head>
<body class="<?= $puedeEditar ? 'modo-admin' : 'solo-lectura' ?> <?= $embed_camara ? 'embed-camara' : '' ?>">
<?php if (!$embed_camara) include 'sidebar.php'; ?>

<main class="main-content">
    <section class="content">
        <?php if ($mensaje !== ''): ?>
            <div class="alerta <?= h($tipoMensaje) ?>"><?= h($mensaje) ?></div>
        <?php endif; ?>

        <?php if (!$embed_camara): ?>
        <?php /* La pantalla normal: maestro a la izquierda y listado a la derecha,
                 el mismo diseño de usuarios, equipos, impresoras, remotos y chips.
                 La planilla completa queda solo para la ventana que se abre desde
                 la vista de sucursal (embed). */ ?>
        <div class="page-dos-columnas">

            <?php if ($puedeEditar): ?>
            <div class="form-column">
                <section class="maestro">
                    <div class="maestro-head">
                        <div class="maestro-title">
                            <h2><i class="fas fa-video"></i> Crear / editar cámara</h2>
                            <span id="camMaestroSub">Aprieta una fila del listado para cargarla acá.</span>
                        </div>
                        <button type="button" class="btn yellow admin-only" onclick="nuevaCamaraMaestro()" title="Dejar el formulario en blanco para cargar una cámara nueva"><i class="fas fa-plus"></i> Nueva</button>
                    </div>

                    <form method="POST" id="formCamara" autocomplete="off" class="cuerpo-maestro">
                        <input type="hidden" name="accion" value="guardar_camara">
                        <input type="hidden" name="id" id="cam_id">

                        <div class="form-grid">
                            <div>
                                <label>Nombre</label>
                                <input class="form-control" type="text" name="nombre" id="cam_nombre" placeholder="Ej: Antof 01">
                            </div>
                            <div class="form-grid-2">
                                <div>
                                    <label>Marca</label>
                                    <input class="form-control" type="text" name="marca_modelo" id="cam_marca" placeholder="EZVIZ">
                                </div>
                                <div>
                                    <label>Tipo</label>
                                    <input class="form-control" type="text" name="tipo_equipo" id="cam_tipo" placeholder="wifi">
                                </div>
                            </div>
                            <div>
                                <label>Sucursal</label>
                                <select class="form-control" name="sucursal" id="cam_sucursal">
                                    <option value="">Sin sucursal</option>
                                    <?php foreach ($sucursalesCamara as $sucOpc): ?>
                                        <option value="<?= h($sucOpc) ?>"><?= h($sucOpc) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div>
                                <label>Ubicación</label>
                                <input class="form-control" type="text" name="ubicacion" id="cam_ubicacion" placeholder="Bodega">
                            </div>
                            <div class="form-grid-2">
                                <div>
                                    <label>URL / IP</label>
                                    <input class="form-control" type="text" name="ip_url" id="cam_ip" placeholder="10.100.1.20">
                                </div>
                                <div>
                                    <label>Estado</label>
                                    <select class="form-control" name="estado" id="cam_estado">
                                        <?php foreach (['Activa', 'Mala', 'Fuera de servicio'] as $estOpc): ?>
                                            <option value="<?= h($estOpc) ?>"><?= h($estOpc) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="form-grid-2">
                                <div>
                                    <label>Usuario de acceso</label>
                                    <input class="form-control" type="text" name="usuario_acceso" id="cam_usuario" placeholder="Usuario de la cámara">
                                </div>
                                <div>
                                    <label>Clave <small style="text-transform:none;font-weight:800;color:#888;">cifrada</small></label>
                                    <input class="form-control" type="text" name="clave" id="cam_clave" placeholder="Clave de acceso">
                                </div>
                            </div>
                            <div>
                                <?php /* Acá es donde está hoy el acceso de la mayoría: la cuenta
                                         de la app EZVIZ. Antes no se veía en ninguna pantalla. */ ?>
                                <label>Comentario / acceso</label>
                                <input class="form-control" type="text" name="comentario" id="cam_comentario" placeholder="Ej: Acceso APP EZVIZ: correo / clave">
                            </div>
                            <?php foreach ($columnasCamara as $col): ?>
                                <div>
                                    <label><?= h($col['nombre']) ?></label>
                                    <input class="form-control" type="text" name="extra[<?= (int)$col['id'] ?>]" id="cam_extra_<?= (int)$col['id'] ?>">
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <?php /* Los tres en una línea y pegados al pie, como en las otras secciones. */ ?>
                        <div class="form-actions">
                            <button type="submit" class="btn yellow"><i class="fas fa-save"></i> Guardar</button>
                            <button type="button" class="btn gray" onclick="limpiarCamaraMaestro()"><i class="fas fa-rotate-left"></i> Limpiar</button>
                            <button type="submit" class="btn red delete-btn" id="btnEliminarCamara" name="accion" value="eliminar_camara" formnovalidate style="display:none" onclick="return confirm('¿Enviar esta cámara a la papelera?');"><i class="fas fa-trash"></i> Eliminar</button>
                        </div>
                    </form>
                </section>
            </div>
            <?php endif; ?>

            <div class="table-column">
                <section class="maestro">
                    <?php /* Un solo título, con el botón de crear al lado: el maestro de
                             la izquierda ya no se muestra. */ ?>
                    <div class="maestro-head">
                        <div class="maestro-title">
                            <h2><i class="fas fa-list"></i> Listado de Cámaras</h2>
                            <span><?= count($camaras) ?> resultado(s)</span>
                        </div>
                        <?php if ($puedeEditar): ?>
                            <div class="cam-titulo-acciones">
                                <button type="button" class="btn-nueva-camara" onclick="nuevaFichaCamara()">
                                    <i class="fas fa-plus"></i> Nueva cámara
                                </button>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="toolbar">
                        <?php if ($volver_sucursal_cam !== ''): ?>
                            <a class="btn dark" href="sucursales_infra.php?sucursal=<?= rawurlencode($volver_sucursal_cam) ?>" style="margin-right:10px;">
                                <i class="fas fa-arrow-left"></i> Volver a <?= h($volver_sucursal_cam) ?>
                            </a>
                        <?php endif; ?>
                        <form method="GET" class="filters">
                            <div>
                                <label>Buscar</label>
                                <input class="form-control" type="text" name="q" value="<?= h($q) ?>" placeholder="Marca o nombre de camara...">
                            </div>
                            <?php if ($volver_sucursal_cam !== ''): ?>
                                <input type="hidden" name="volver" value="<?= h($volver_sucursal_cam) ?>">
                            <?php endif; ?>
                            <button type="submit" class="btn dark"><i class="fas fa-search"></i> Filtrar</button>
                        </form>
                    </div>

                    <div class="table-wrap">
                        <?php if (!$camaras): ?>
                            <div class="empty">No hay cámaras registradas.</div>
                        <?php else: ?>
                        <table id="camsTable">
                            <thead>
                                <tr>
                                    <?php /* Un dato por celda y una línea por celda. */ ?>
                                    <?php /* Anchos en píxeles: con diez columnas el reparto por
                                             porcentaje dejaba alguna en cero. */ ?>
                                    <th class="col-num">#</th>
                                    <th style="width:180px;">Nombre</th>
                                    <th style="width:130px;">Marca</th>
                                    <th class="col-tipo">Tipo</th>
                                    <th style="width:145px;">Sucursal</th>
                                    <th style="width:150px;">Ubicación</th>
                                    <th style="width:135px;">URL / IP</th>
                                    <?php /* La clave y el acceso, a la vista en el listado: es lo
                                             que se anda buscando cuando se entra acá. */ ?>
                                    <?php if ($puedeEditar): ?>
                                        <th class="col-clave">Clave</th>
                                    <?php endif; ?>
                                    <th style="width:260px;">Acceso / comentario</th>
                                    <th class="col-estado">Estado</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php $filaNumCam = 0; ?>
                            <?php foreach ($camaras as $c):
                                $filaNumCam++;
                                $extrasFila = extrasCamara($c['notas'] ?? '');
                                $fichaCam = [
                                    'id' => (int)$c['id'],
                                    'nombre' => $c['nombre'] ?? '',
                                    'marca_modelo' => $c['marca_modelo'] ?? '',
                                    'tipo_equipo' => $c['tipo_equipo'] ?? '',
                                    'sucursal' => $c['sucursal'] ?? '',
                                    'ubicacion' => $c['ubicacion'] ?? '',
                                    'ip_url' => $c['ip_url'] ?? '',
                                    'estado' => $c['estado'] ?? '',
                                    'clave' => $puedeEditar ? descifrarClaveCamara($c['clave_enc'] ?? '') : '',
                                    'usuario_acceso' => $c['usuario_acceso'] ?? '',
                                    'comentario' => $c['comentario'] ?? '',
                                    'extra' => $extrasFila,
                                ];
                                $claveCam = $puedeEditar ? trim((string)descifrarClaveCamara($c['clave_enc'] ?? '')) : '';
                                $comentarioCam = trim((string)($c['comentario'] ?? ''));
                                $usuarioCam = trim((string)($c['usuario_acceso'] ?? ''));
                                $vacioCam = '<span class="vacio">—</span>';
                                $nomCam = trim((string)($c['nombre'] ?? ''));
                                $marcaCam = trim((string)($c['marca_modelo'] ?? ''));
                                $tipoCam = trim((string)($c['tipo_equipo'] ?? ''));
                                $sucCam = trim((string)($c['sucursal'] ?? ''));
                                $ubiCam = trim((string)($c['ubicacion'] ?? ''));
                                $ipCam = trim((string)($c['ip_url'] ?? ''));
                                $estCam = trim((string)($c['estado'] ?? ''));
                            ?>
                                <tr data-cam-id="<?= (int)$c['id'] ?>"
                                    <?php if ($puedeEditar): ?>data-record='<?= h(json_encode($fichaCam, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_APOS)) ?>' onclick="abrirFichaCamara(this)" title="Aprieta la fila para cargar esta cámara en el maestro"<?php endif; ?>>
                                    <td class="col-num"><?= (int)$filaNumCam ?></td>
                                    <td title="<?= h($nomCam) ?>"><?= $nomCam !== '' ? '<b>' . h($nomCam) . '</b>' : $vacioCam ?></td>
                                    <td title="<?= h($marcaCam) ?>"><?= $marcaCam !== '' ? h($marcaCam) : $vacioCam ?></td>
                                    <td class="col-tipo" title="<?= h($tipoCam) ?>"><?= $tipoCam !== '' ? h($tipoCam) : $vacioCam ?></td>
                                    <td title="<?= h($sucCam) ?>"><?= $sucCam !== '' ? h($sucCam) : $vacioCam ?></td>
                                    <td title="<?= h($ubiCam) ?>"><?= $ubiCam !== '' ? h($ubiCam) : $vacioCam ?></td>
                                    <td title="<?= h($ipCam) ?>"><?= $ipCam !== '' ? '<span class="mono">' . h($ipCam) . '</span>' : $vacioCam ?></td>
                                    <?php if ($puedeEditar): ?>
                                        <td class="col-clave" title="<?= h($claveCam) ?><?= $usuarioCam !== '' ? ' · Usuario: ' . h($usuarioCam) : '' ?>">
                                            <?= $claveCam !== '' ? '<span class="mono">' . h($claveCam) . '</span>' : $vacioCam ?>
                                        </td>
                                    <?php endif; ?>
                                    <td title="<?= h($comentarioCam) ?>"><?= $comentarioCam !== '' ? h($comentarioCam) : $vacioCam ?></td>
                                    <td class="col-estado" title="<?= h($estCam) ?>">
                                        <?php if ($estCam !== ''): ?>
                                            <span class="pastilla-estado <?= strtolower($estCam) === 'activa' ? 'ok' : 'mala' ?>"><?= h($estCam) ?></span>
                                        <?php else: ?>
                                            <?= $vacioCam ?>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php endif; ?>
                    </div>
                </section>
            </div>

        </div>
        <?php endif; ?>

        <?php /* De acá para abajo, la planilla completa: es lo que se abre desde la
                 vista de sucursal y se deja tal cual estaba. */ ?>
        <section class="maestro" <?= $embed_camara ? '' : 'hidden' ?>>
            <div class="toolbar">
                <p class="plan-nota" style="margin:0">
                    Maestro completo: <b><?= count($camaras) ?></b> c&aacute;mara(s).
                    <?php if ($sucursal_camara !== ''): ?>Las que agregues nacen en <b><?= h($sucursal_camara) ?></b>.<?php endif; ?>
                </p>
            </div>

            <div class="plan-wrap">
                <form method="POST" id="formPlanillaCamaras" autocomplete="off">
                    <input type="hidden" name="accion" value="guardar_planilla">
                    <input type="hidden" name="eliminar_ids" id="eliminarIdsCam" value="">
                    <?php if ($embed_camara): ?>
                        <input type="hidden" name="embed" value="1">
                        <input type="hidden" name="sucursal_filtro" value="<?= h($sucursal_camara) ?>">
                    <?php endif; ?>
                    <?php if ($volver_sucursal_cam !== ''): ?>
                        <input type="hidden" name="volver" value="<?= h($volver_sucursal_cam) ?>">
                    <?php endif; ?>

                    <input type="hidden" name="eliminar_columnas" id="eliminarColumnasCam" value="">
                    <div class="plan">
                        <div class="plan-head" id="planCabeceraCam" style="grid-template-columns:<?= h($gridCamara) ?>">
                            <span>Nombre</span><span>Marca</span><span>Tipo</span><span>Sucursal</span>
                            <span>Ubicaci&oacute;n</span><span>URL / IP</span><span>Clave</span><span>Estado</span>
                            <?php foreach ($columnasCamara as $col): ?>
                                <span class="plan-col-propia" data-col="<?= (int)$col['id'] ?>">
                                    <input type="text" name="columnas[<?= (int)$col['id'] ?>]" value="<?= h($col['nombre']) ?>" placeholder="Nombre" aria-label="Nombre de la columna" <?= $puedeEditar ? '' : 'readonly' ?>>
                                    <?php if ($puedeEditar): ?>
                                        <button type="button" onclick="quitarColumnaCamara(this, '<?= (int)$col['id'] ?>')" title="Quitar esta columna" aria-label="Quitar esta columna">&times;</button>
                                    <?php endif; ?>
                                </span>
                            <?php endforeach; ?>
                            <span></span>
                        </div>
                        <div id="planFilasCam">
                            <?php foreach ($camaras as $i => $c):
                                $claveVisible = $puedeEditar ? descifrarClaveCamara($c['clave_enc'] ?? '') : '';
                            ?>
                                <?php $extrasFila = extrasCamara($c['notas'] ?? ''); ?>
                                <div class="plan-fila" data-fila data-id="<?= (int)$c['id'] ?>" style="grid-template-columns:<?= h($gridCamara) ?>">
                                    <input type="hidden" name="cam[<?= $i ?>][id]" value="<?= (int)$c['id'] ?>">
                                    <div class="plan-celda"><input type="text" name="cam[<?= $i ?>][nombre]" value="<?= h($c['nombre'] ?? '') ?>" placeholder="Antof 01" <?= $puedeEditar ? '' : 'readonly' ?>></div>
                                    <div class="plan-celda"><input type="text" name="cam[<?= $i ?>][marca_modelo]" value="<?= h($c['marca_modelo'] ?? '') ?>" placeholder="EZVIZ" <?= $puedeEditar ? '' : 'readonly' ?>></div>
                                    <div class="plan-celda"><input type="text" name="cam[<?= $i ?>][tipo_equipo]" value="<?= h($c['tipo_equipo'] ?? '') ?>" <?= $puedeEditar ? '' : 'readonly' ?>></div>
                                    <div class="plan-celda">
                                        <select name="cam[<?= $i ?>][sucursal]" <?= $puedeEditar ? '' : 'disabled' ?>>
                                            <option value="">Sin sucursal</option>
                                            <?php foreach ($sucursalesCamara as $sucOpc): ?>
                                                <option value="<?= h($sucOpc) ?>" <?= trim((string)($c['sucursal'] ?? '')) === $sucOpc ? 'selected' : '' ?>><?= h($sucOpc) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="plan-celda"><input type="text" name="cam[<?= $i ?>][ubicacion]" value="<?= h($c['ubicacion'] ?? '') ?>" placeholder="Bodega" <?= $puedeEditar ? '' : 'readonly' ?>></div>
                                    <div class="plan-celda"><input type="text" name="cam[<?= $i ?>][ip_url]" value="<?= h($c['ip_url'] ?? '') ?>" placeholder="10.100.1.20" <?= $puedeEditar ? '' : 'readonly' ?>></div>
                                    <div class="plan-celda">
                                        <?php if ($puedeEditar): ?>
                                            <input type="text" name="cam[<?= $i ?>][clave]" value="<?= h($claveVisible) ?>">
                                        <?php else: ?>
                                            <input type="text" value="<?= !empty($c['clave_enc']) ? 'Bloqueada' : 'Sin clave' ?>" readonly>
                                        <?php endif; ?>
                                    </div>
                                    <div class="plan-celda">
                                        <select name="cam[<?= $i ?>][estado]" <?= $puedeEditar ? '' : 'disabled' ?>>
                                            <?php foreach (['Activa', 'Mala', 'Fuera de servicio'] as $estOpc): ?>
                                                <option value="<?= h($estOpc) ?>" <?= trim((string)($c['estado'] ?? '')) === $estOpc ? 'selected' : '' ?>><?= h($estOpc) ?></option>
                                            <?php endforeach; ?>
                                            <?php $estActual = trim((string)($c['estado'] ?? '')); ?>
                                            <?php if ($estActual !== '' && !in_array($estActual, ['Activa', 'Mala', 'Fuera de servicio'], true)): ?>
                                                <option value="<?= h($estActual) ?>" selected><?= h($estActual) ?></option>
                                            <?php endif; ?>
                                        </select>
                                    </div>
                                    <?php foreach ($columnasCamara as $col): ?>
                                        <div class="plan-celda" data-col="<?= (int)$col['id'] ?>">
                                            <input type="text" name="cam[<?= $i ?>][extra][<?= (int)$col['id'] ?>]" value="<?= h($extrasFila['c' . (int)$col['id']] ?? '') ?>" <?= $puedeEditar ? '' : 'readonly' ?>>
                                        </div>
                                    <?php endforeach; ?>
                                    <div class="plan-celda">
                                        <?php if ($puedeEditar): ?>
                                            <button type="button" class="plan-quitar" onclick="quitarFilaCamara(this)" title="Quitar esta c&aacute;mara" aria-label="Quitar esta c&aacute;mara"><i class="fas fa-trash"></i></button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <?php if ($puedeEditar): ?>
                        <div class="plan-acciones">
                            <button type="button" class="plan-agregar" onclick="agregarFilaCamara()"><i class="fas fa-plus"></i> Agregar</button>
                            <button type="button" class="plan-col-add" onclick="agregarColumnaCamara()"><i class="fas fa-plus"></i> Columna</button>
                            <button type="submit" class="btn yellow"><i class="fas fa-save"></i> Guardar</button>
                            <?php if ($embed_camara): ?>
                                <button type="button" class="btn dark" onclick="cerrarVentanaCamara()">Cerrar</button>
                            <?php endif; ?>
                        </div>
                        <p class="plan-nota">La clave se guarda cifrada. Las filas y columnas que saques se borran al guardar.</p>
                    <?php endif; ?>
                </form>
            </div>
        </section>
    </section>
</main>

<?php if ($puedeEditar): ?>
<?php /*
   LA FICHA DE LA CÁMARA
   Se aprieta una fila y entra este panel por la derecha, igual que en las otras
   secciones. Los datos vienen con la fila, así que no se pide nada al servidor.
   El guardado escribe siempre las mismas columnas, así que TODAS viajan en el
   formulario: las columnas extra también, porque de ahí se rearma "notas".
*/ ?>
<aside id="panelCamara" class="panel-camara" aria-hidden="true">
    <div class="panel-cam-head">
        <div class="panel-cam-quien">
            <span class="panel-cam-icono"><i class="fas fa-video"></i></span>
            <div>
                <h2 id="camFichaNombre">Ficha de la cámara</h2>
                <span class="sub" id="camFichaSub"></span>
                <div class="cam-acciones-cabecera">
                    <a class="cam-accion-cabecera" id="camFichaAbrir" href="#" target="_blank" rel="noopener">
                        <i class="fas fa-up-right-from-square"></i> Abrir por su IP
                    </a>
                    <?php /* El borrado usa el mismo POST del maestro: por eso el botón vive
                             fuera del formulario pero apunta a él con "form". */ ?>
                    <button type="submit" class="cam-accion-cabecera borrar" id="camFichaBorrar"
                            form="formFichaCamara" name="accion" value="eliminar_camara" formnovalidate
                            onclick="return confirm('¿Enviar esta cámara a la papelera?');">
                        <i class="fas fa-trash"></i> Eliminar cámara
                    </button>
                </div>
            </div>
        </div>
        <button type="button" class="panel-cam-cerrar" onclick="cerrarFichaCamara()" title="Cerrar la ficha (Esc)">&times;</button>
    </div>

    <form method="POST" id="formFichaCamara" autocomplete="off" onsubmit="return confirmarGuardarFichaCamara(event)">
        <input type="hidden" name="accion" value="guardar_camara">
        <input type="hidden" name="id" id="camf_id">

        <div class="panel-cam-cuerpo" id="camPanelCuerpo"></div>

        <div class="panel-cam-pie">
            <button type="submit" class="btn-cam-guardar">Guardar cambios</button>
            <button type="button" class="btn-cam-cancelar" onclick="cerrarFichaCamara()">Cancelar cambios</button>
        </div>
    </form>
</aside>
<?php endif; ?>

<?php if ($puedeEditar): ?>
<?php /* Molde de una fila en blanco para el botón Agregar. */ ?>
<template id="moldeFilaCam">
    <div class="plan-fila" data-fila data-id="" style="grid-template-columns:<?= h($gridCamara) ?>">
        <input type="hidden" name="cam[__i__][id]" value="">
        <div class="plan-celda"><input type="text" name="cam[__i__][nombre]" placeholder="Antof 01"></div>
        <div class="plan-celda"><input type="text" name="cam[__i__][marca_modelo]" placeholder="EZVIZ"></div>
        <div class="plan-celda"><input type="text" name="cam[__i__][tipo_equipo]"></div>
        <div class="plan-celda">
            <?php /* En la ventana de una sucursal, la cámara nueva ya viene con ella. */ ?>
            <select name="cam[__i__][sucursal]">
                <option value="">Sin sucursal</option>
                <?php foreach ($sucursalesCamara as $sucOpc): ?>
                    <option value="<?= h($sucOpc) ?>" <?= ($sucursal_camara !== '' && $sucursal_camara === $sucOpc) ? 'selected' : '' ?>><?= h($sucOpc) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="plan-celda"><input type="text" name="cam[__i__][ubicacion]" placeholder="Bodega"></div>
        <div class="plan-celda"><input type="text" name="cam[__i__][ip_url]" placeholder="10.100.1.20"></div>
        <div class="plan-celda"><input type="text" name="cam[__i__][clave]"></div>
        <div class="plan-celda">
            <select name="cam[__i__][estado]">
                <option value="Activa">Activa</option>
                <option value="Mala">Mala</option>
                <option value="Fuera de servicio">Fuera de servicio</option>
            </select>
        </div>
        <?php foreach ($columnasCamara as $col): ?>
            <div class="plan-celda" data-col="<?= (int)$col['id'] ?>"><input type="text" name="cam[__i__][extra][<?= (int)$col['id'] ?>]"></div>
        <?php endforeach; ?>
        <div class="plan-celda">
            <button type="button" class="plan-quitar" onclick="quitarFilaCamara(this)" title="Quitar esta fila" aria-label="Quitar esta fila"><i class="fas fa-trash"></i></button>
        </div>
    </div>
</template>
<?php endif; ?>

<script>
/* =========================================================
   EL MAESTRO DE LA IZQUIERDA
   Se aprieta una fila del listado y la cámara se carga acá. Mismo
   comportamiento que en usuarios, equipos, impresoras, remotos y chips.
   ========================================================= */
function setValCam(id, value){
    const el = document.getElementById(id);
    if(el) el.value = value == null ? '' : value;
}

function textoMaestroCamara(data){
    const sub = document.getElementById('camMaestroSub');
    if(!sub) return;
    if(!data){
        sub.textContent = 'Aprieta una fila del listado para cargarla acá.';
        return;
    }
    const partes = [];
    if(data.nombre) partes.push(data.nombre);
    if(data.sucursal) partes.push(data.sucursal);
    if(data.ubicacion) partes.push(data.ubicacion);
    sub.textContent = 'Editando: ' + (partes.length ? partes.join(' · ') : 'cámara sin datos');
}

function marcarFilaCamara(id){
    document.querySelectorAll('#camsTable tbody tr.fila-en-maestro')
        .forEach(tr => tr.classList.remove('fila-en-maestro'));
    const clave = String(id || '').trim();
    if(clave === '') return;
    const fila = document.querySelector('#camsTable tbody tr[data-cam-id="' + clave + '"]');
    if(fila) fila.classList.add('fila-en-maestro');
}

function limpiarCamaraMaestro(){
    const form = document.getElementById('formCamara');
    if(form) form.reset();
    setValCam('cam_id', '');
    /* Los campos de las columnas agregadas también quedan en blanco. */
    document.querySelectorAll('#formCamara [id^="cam_extra_"]').forEach(el => el.value = '');
    const btnEliminar = document.getElementById('btnEliminarCamara');
    if(btnEliminar) btnEliminar.style.display = 'none';
    marcarFilaCamara('');
    textoMaestroCamara(null);
}

function nuevaCamaraMaestro(){
    limpiarCamaraMaestro();
    const sub = document.getElementById('camMaestroSub');
    if(sub) sub.textContent = 'Cámara nueva: llena los datos y guarda.';
    const nombre = document.getElementById('cam_nombre');
    if(nombre) nombre.focus();
}

/* =========================================================
   LA FICHA DE LA CÁMARA
   El panel ancho que se abre encima del listado. Los datos vienen con la fila,
   así que abrir es instantáneo. El maestro escondido se sigue cargando porque de
   ahí sale el borrado.
   ========================================================= */
const SUCURSALES_CAM = <?= json_encode(array_values($sucursalesCamara), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const COLUMNAS_CAM = <?= json_encode($columnasCamara, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
let camaraEnFicha = null;

function escaparCam(v){
    return String(v == null ? '' : v).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
}

function campoCam(rotulo, nombre, valor, opciones){
    const o = opciones || {};
    const id = o.id || ('camf_' + nombre);
    return '<div class="cam-dato' + (o.ancho ? ' ancho' : '') + '">' +
           '<label class="rotulo" for="' + id + '">' + escaparCam(rotulo) + '</label>' +
           '<input type="text" name="' + nombre + '" id="' + id + '" class="' + (o.mono ? 'mono-campo' : '') + '"' +
           ' value="' + escaparCam(String(valor ?? '').trim()) + '" placeholder="' + escaparCam(o.pista || '') + '">' +
           (o.ayuda ? '<small class="cam-pista">' + escaparCam(o.ayuda) + '</small>' : '') +
           '</div>';
}

function selectCam(rotulo, nombre, valor, lista, opciones){
    const o = opciones || {};
    const v = String(valor ?? '').trim();
    const opts = lista.slice();
    if(v !== '' && !opts.includes(v)) opts.push(v);
    return '<div class="cam-dato' + (o.ancho ? ' ancho' : '') + '">' +
           '<label class="rotulo" for="camf_' + nombre + '">' + escaparCam(rotulo) + '</label>' +
           '<select name="' + nombre + '" id="camf_' + nombre + '">' +
           (o.sinVacio ? '' : '<option value="">' + escaparCam(o.textoVacio || '— Seleccionar —') + '</option>') +
           opts.map(x => '<option value="' + escaparCam(x) + '"' + (x === v ? ' selected' : '') + '>' + escaparCam(x) + '</option>').join('') +
           '</select></div>';
}

function pintarFichaCamara(d){
    const datos = d || {};
    document.getElementById('camf_id').value = datos.id || '';

    let html = '<div class="cam-grupo"><h3 class="cam-grupo-titulo">Qué cámara es</h3><div class="cam-datos">' +
        campoCam('Nombre', 'nombre', datos.nombre, {pista: 'Ej: Antof 01'}) +
        campoCam('Marca', 'marca_modelo', datos.marca_modelo, {pista: 'EZVIZ'}) +
        campoCam('Tipo', 'tipo_equipo', datos.tipo_equipo, {pista: 'wifi'}) +
        selectCam('Estado', 'estado', datos.estado || 'Activa', ['Activa', 'Mala', 'Fuera de servicio'], {sinVacio: true}) +
        '</div></div>';

    html += '<div class="cam-grupo"><h3 class="cam-grupo-titulo">Dónde está</h3><div class="cam-datos">' +
        selectCam('Sucursal', 'sucursal', datos.sucursal, SUCURSALES_CAM, {textoVacio: 'Sin sucursal'}) +
        campoCam('Ubicación', 'ubicacion', datos.ubicacion, {pista: 'Bodega'}) +
        campoCam('URL / IP', 'ip_url', datos.ip_url, {ancho: true, mono: true, pista: '10.100.1.20'}) +
        '</div></div>';

    html += '<div class="cam-grupo"><h3 class="cam-grupo-titulo">Cómo se entra</h3><div class="cam-datos">' +
        campoCam('Usuario de acceso', 'usuario_acceso', datos.usuario_acceso, {pista: 'Usuario de la cámara'}) +
        campoCam('Clave', 'clave', datos.clave, {mono: true, pista: 'Clave de acceso', ayuda: 'Se guarda cifrada.'}) +
        campoCam('Comentario / acceso', 'comentario', datos.comentario,
                 {ancho: true, pista: 'Ej: Acceso APP EZVIZ: correo / clave'}) +
        '</div></div>';

    /* Las columnas que agregó el usuario en la planilla. Viajan siempre: de ellas
       se rearma la columna "notas" al guardar. */
    if(COLUMNAS_CAM.length){
        html += '<div class="cam-grupo"><h3 class="cam-grupo-titulo">Columnas agregadas</h3><div class="cam-datos">' +
            COLUMNAS_CAM.map(col => {
                const valor = (datos.extra && datos.extra['c' + col.id]) ? datos.extra['c' + col.id] : '';
                return campoCam(col.nombre, 'extra[' + col.id + ']', valor, {id: 'camf_extra_' + col.id});
            }).join('') +
            '</div></div>';
    }

    document.getElementById('camPanelCuerpo').innerHTML = html;
}

function abrirFichaCamara(fila){
    const panel = document.getElementById('panelCamara');
    const datos = JSON.parse(fila.dataset.record || '{}');
    if(!panel){ editarCamara(fila); return; }

    /* El maestro escondido se sigue cargando: de ahí sale el borrado. */
    editarCamara(fila);
    camaraEnFicha = datos;

    document.getElementById('camFichaNombre').textContent =
        (datos.nombre || datos.marca_modelo || 'Cámara sin nombre');
    document.getElementById('camFichaSub').textContent =
        [datos.sucursal || 'Sin sucursal', datos.ubicacion, datos.ip_url].filter(Boolean).join(' · ');

    const borrar = document.getElementById('camFichaBorrar');
    if(borrar) borrar.disabled = false;

    pintarFichaCamara(datos);
    actualizarEnlaceCamara();
    panel.classList.add('abierto');
    panel.setAttribute('aria-hidden', 'false');
}

/* El enlace "Abrir por su IP" solo sirve si hay dirección. */
function actualizarEnlaceCamara(){
    const enlace = document.getElementById('camFichaAbrir');
    const campo = document.getElementById('camf_ip_url');
    if(!enlace) return;

    const valor = String((campo ? campo.value : '') || '').trim();
    if(valor === ''){
        enlace.style.display = 'none';
        enlace.removeAttribute('href');
        return;
    }
    enlace.style.display = 'inline-flex';
    enlace.href = /^https?:\/\//i.test(valor) ? valor : ('http://' + valor);
}

/* Una cámara nueva: la misma ficha en blanco. Sin id, el servidor la crea. */
function nuevaFichaCamara(){
    const panel = document.getElementById('panelCamara');
    if(!panel){ nuevaCamaraMaestro(); return; }

    limpiarCamaraMaestro();
    camaraEnFicha = null;
    document.getElementById('camFichaNombre').textContent = 'Cámara nueva';
    document.getElementById('camFichaSub').textContent = 'Llena los datos y aprieta Guardar cambios';
    const borrar = document.getElementById('camFichaBorrar');
    if(borrar) borrar.disabled = true;

    pintarFichaCamara({});
    actualizarEnlaceCamara();
    panel.classList.add('abierto');
    panel.setAttribute('aria-hidden', 'false');

    const nombre = document.getElementById('camf_nombre');
    if(nombre) nombre.focus();
}

function cerrarFichaCamara(){
    const panel = document.getElementById('panelCamara');
    if(!panel) return;
    panel.classList.remove('abierto');
    panel.setAttribute('aria-hidden', 'true');
    marcarFilaCamara('');
}

function confirmarGuardarFichaCamara(event){
    /* Si el que mandó fue "Eliminar", ya preguntó su propio aviso. */
    const boton = event.submitter;
    if(boton && boton.value === 'eliminar_camara') return true;

    const nombre = document.getElementById('camf_nombre');
    const marca = document.getElementById('camf_marca_modelo');
    if((!nombre || nombre.value.trim() === '') && (!marca || marca.value.trim() === '')){
        event.preventDefault();
        alert('Una cámara necesita al menos nombre o marca.');
        nombre && nombre.focus();
        return false;
    }

    const suc = document.getElementById('camf_sucursal');
    if(!confirm('¿Guardar los cambios de esta cámara?\n\n' +
                ((nombre && nombre.value) || (marca && marca.value) || 'sin nombre') +
                ' · ' + ((suc && suc.value) || 'sin sucursal'))){
        event.preventDefault();
        return false;
    }
    return true;
}

document.addEventListener('keydown', function(e){
    if(e.key === 'Escape') cerrarFichaCamara();
});

function editarCamara(fila){
    const d = JSON.parse(fila.dataset.record || '{}');
    setValCam('cam_id', d.id);
    setValCam('cam_nombre', d.nombre);
    setValCam('cam_marca', d.marca_modelo);
    setValCam('cam_tipo', d.tipo_equipo);
    setValCam('cam_sucursal', d.sucursal);
    setValCam('cam_ubicacion', d.ubicacion);
    setValCam('cam_ip', d.ip_url);
    setValCam('cam_estado', d.estado);
    setValCam('cam_clave', d.clave);
    setValCam('cam_usuario', d.usuario_acceso);
    setValCam('cam_comentario', d.comentario);

    /* Las columnas que agregó el usuario vienen como {c3: "valor"}. */
    document.querySelectorAll('#formCamara [id^="cam_extra_"]').forEach(el => {
        const idCol = el.id.replace('cam_extra_', '');
        el.value = (d.extra && d.extra['c' + idCol]) ? d.extra['c' + idCol] : '';
    });

    const btnEliminar = document.getElementById('btnEliminarCamara');
    if(btnEliminar) btnEliminar.style.display = 'inline-flex';
    marcarFilaCamara(d.id);
    textoMaestroCamara(d);

    const form = document.getElementById('formCamara');
    if(form) form.scrollTo({top: 0, behavior: 'smooth'});
}

/*
   Misma regla que en las otras secciones: el maestro se baja hasta quedar a la
   altura del listado, pero solo con lo que sobre. Acá las dos cajas arrancan
   igual, así que queda en línea.
*/
function alinearMaestroCamaras(){
    const col = document.querySelector('.page-dos-columnas .form-column');
    const caja = col ? col.querySelector('.maestro') : null;
    const form = document.getElementById('formCamara');
    const referencia = document.querySelector('.table-column > .maestro');
    if(!col || !caja || !form || !referencia) return;

    col.style.paddingTop = '0px';
    const dif = Math.round(referencia.getBoundingClientRect().top - col.getBoundingClientRect().top);
    if(dif <= 0) return;

    const necesita = caja.clientHeight + (form.scrollHeight - form.clientHeight);
    const sobra = Math.round(col.clientHeight - necesita);
    col.style.paddingTop = Math.max(0, Math.min(dif, sobra)) + 'px';
}

document.addEventListener('DOMContentLoaded', alinearMaestroCamaras);
window.addEventListener('load', alinearMaestroCamaras);
window.addEventListener('resize', alinearMaestroCamaras);


/* --- Planilla de cámaras: se edita en la misma grilla y se guarda de una vez.
       Solo se usa en la ventana que se abre desde la vista de sucursal. --- */
let seqFilaCamara = <?= count($camaras) ?>;

/* Al cargar, las listas de borrado parten vacías: el navegador puede restaurar
   el valor anterior de un campo oculto al recargar, y eso borraría cámaras que
   nadie sacó. */
document.addEventListener('DOMContentLoaded', function(){
    ['eliminarIdsCam', 'eliminarColumnasCam'].forEach(function(id){
        const campo = document.getElementById(id);
        if (campo) campo.value = '';
    });
});

function agregarFilaCamara(){
    const cont = document.getElementById('planFilasCam');
    const molde = document.getElementById('moldeFilaCam');
    if(!cont || !molde) return;
    const i = seqFilaCamara++;
    cont.insertAdjacentHTML('beforeend', molde.innerHTML.replace(/__i__/g, i));
    const nueva = cont.lastElementChild;
    /* Si se agregaron columnas sin guardar todavía, la fila nueva también las lleva. */
    document.querySelectorAll('#planCabeceraCam .plan-col-propia').forEach(cab => {
        const clave = cab.dataset.col;
        if(nueva.querySelector('[data-col="' + clave + '"]')) return;
        const celda = document.createElement('div');
        celda.className = 'plan-celda';
        celda.dataset.col = clave;
        celda.innerHTML = '<input type="text" name="cam[' + i + '][extra][' + clave + ']">';
        nueva.insertBefore(celda, nueva.lastElementChild);
    });
    repintarAnchosCamara();
    const primero = nueva ? nueva.querySelector('input:not([type=hidden]), select') : null;
    if(primero) primero.focus();
}

/* La fila sale de la vista y su id viaja para borrarla al guardar. */
function quitarFilaCamara(boton){
    const fila = boton.closest('[data-fila]');
    if(!fila) return;
    const id = fila.dataset.id || '';
    const campoNombre = fila.querySelector('[name$="[nombre]"]');
    const nombre = (campoNombre && campoNombre.value.trim()) ? campoNombre.value.trim() : 'esta cámara';
    if(id && !confirm('¿Sacar ' + nombre + ' del maestro? Se borra al guardar.')) return;
    if(id){
        const oculto = document.getElementById('eliminarIdsCam');
        oculto.value = oculto.value ? (oculto.value + ',' + id) : id;
    }
    fila.remove();
}

/* --- Columnas que agrega el usuario: se escriben en la cabecera y quedan al
       guardar. Cada fila recibe su casilla. --- */
let seqColumnaCamara = 0;

function anchosCamara(){
    /* Se recalculan los anchos: las 8 fijas, una por columna agregada y el basurero. */
    const cuantas = document.querySelectorAll('#planCabeceraCam .plan-col-propia').length;
    return 'minmax(104px,1.2fr) minmax(96px,1fr) minmax(92px,1fr) minmax(104px,1.1fr)'
        + ' minmax(96px,1fr) minmax(120px,1.3fr) minmax(96px,1fr) minmax(96px,1fr)'
        + ' minmax(88px,1fr)'.repeat(cuantas) + ' 34px';
}

function repintarAnchosCamara(){
    const cols = anchosCamara();
    document.querySelectorAll('#planCabeceraCam, .plan-fila').forEach(el => el.style.gridTemplateColumns = cols);
}

function agregarColumnaCamara(){
    const cabecera = document.getElementById('planCabeceraCam');
    if(!cabecera) return;
    const clave = 'nueva' + (++seqColumnaCamara);

    const celda = document.createElement('span');
    celda.className = 'plan-col-propia';
    celda.dataset.col = clave;
    celda.innerHTML = '<input type="text" name="columnas[' + clave + ']" placeholder="Nombre" aria-label="Nombre de la columna">'
        + '<button type="button" onclick="quitarColumnaCamara(this, \'' + clave + '\')" title="Quitar esta columna">&times;</button>';
    cabecera.insertBefore(celda, cabecera.lastElementChild);

    document.querySelectorAll('.plan-fila').forEach(fila => {
        const i = (fila.querySelector('[name^="cam["]').name.match(/^cam\[(\w+)\]/) || [])[1];
        const nueva = document.createElement('div');
        nueva.className = 'plan-celda';
        nueva.dataset.col = clave;
        nueva.innerHTML = '<input type="text" name="cam[' + i + '][extra][' + clave + ']">';
        fila.insertBefore(nueva, fila.lastElementChild);
    });

    repintarAnchosCamara();
    celda.querySelector('input').focus();
}

function quitarColumnaCamara(boton, clave){
    if(!confirm('¿Quitar esta columna? Se borra con todo lo que tenga escrito.')) return;
    if(/^\d+$/.test(String(clave))){
        const oculto = document.getElementById('eliminarColumnasCam');
        oculto.value = oculto.value ? (oculto.value + ',' + clave) : clave;
    }
    document.querySelectorAll('[data-col="' + clave + '"]').forEach(el => el.remove());
    repintarAnchosCamara();
}

<?php if ($embed_camara): ?>
/* Ventana incrustada sobre la vista de sucursal: avisa a la página de atrás. */
function cerrarVentanaCamara(){
    if (window.parent !== window) window.parent.postMessage({tipo: 'camara-cerrar'}, '*');
}
<?php if ($camara_guardada_embed): ?>
if (window.parent !== window) window.parent.postMessage({tipo: 'camara-guardada'}, '*');
<?php endif; ?>
<?php endif; ?>

<?php if ($editar_camara_get !== ''): ?>
/* Se llegó desde el lápiz de una sucursal: se resalta esa cámara. */
document.addEventListener('DOMContentLoaded', function(){
    const buscada = <?= json_encode($editar_camara_get, JSON_UNESCAPED_UNICODE) ?>;
    const fila = document.querySelector('[data-fila][data-id="' + buscada + '"]');
    if(!fila) return;
    fila.classList.add('resaltada');
    fila.scrollIntoView({block: 'center'});
    const primero = fila.querySelector('input:not([type=hidden])');
    if(primero) primero.focus();
});
<?php endif; ?>
</script>
</body>
</html>
