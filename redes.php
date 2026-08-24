<?php
/*
   INVENTARIO DE RED
   Los equipos que hacen andar la red de cada sucursal: firewall, switch, router,
   punto de acceso. La misma plantilla del resto del sistema: el listado en grilla
   y, al apretar una fila, la ficha entra por la derecha.

   Vive sobre la tabla redes_equipos, que ya existía y que también alimenta la
   pantalla de Sucursales y el informe por sucursal. Por eso acá no se cambia
   ninguna columna vieja: solo se le agregaron las que faltaban para los firewall
   (nombre, serie, firmware, y el usuario, la clave y la URL con que se entra).
*/
require 'conexion.php';
require 'auth.php';

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function textoRed($valor, int $max): string {
    $valor = trim((string)($valor ?? ''));
    return function_exists('mb_substr') ? mb_substr($valor, 0, $max, 'UTF-8') : substr($valor, 0, $max);
}

/*
   La plata viene escrita como sea: "650.000", "$ 650000", "650000,00". Se deja
   solo el número para que la base la guarde como número.
*/
function plataRed($valor): ?string {
    $txt = trim((string)($valor ?? ''));
    if ($txt === '') return null;

    $txt = str_replace(['$', ' ', '.'], '', $txt);
    $txt = str_replace(',', '.', $txt);
    if (!is_numeric($txt)) return null;

    return number_format((float)$txt, 2, '.', '');
}

/* Una fecha vacía tiene que quedar NULL, no 0000-00-00. */
function fechaRed($valor): ?string {
    $txt = trim((string)($valor ?? ''));
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $txt) ? $txt : null;
}

/* La tabla y sus columnas: lo comparte con redes_carga.php. */
require 'redes_lib.php';

try {
    asegurarTablaRedes($pdo);
} catch (Throwable $e) {
    die('Error preparando el inventario de red: ' . h($e->getMessage()));
}

/*
   Los tipos de los botones de arriba: los de siempre en su orden, más los que
   aparezcan en la base y no estén en la lista (por si el Excel trae otro).
*/
function tiposDeEquipoRed(PDO $pdo): array {
    $tipos = TIPOS_RED;
    try {
        foreach ($pdo->query("SELECT DISTINCT tipo_equipo FROM redes_equipos WHERE TRIM(COALESCE(tipo_equipo,'')) <> ''") as $r) {
            $tipo = trim((string)$r['tipo_equipo']);
            if ($tipo !== '' && !in_array($tipo, $tipos, true)) $tipos[] = $tipo;
        }
    } catch (Throwable $e) { /* la lista de siempre alcanza */ }
    return $tipos;
}

/* El icono de cada tipo, para los botones de arriba. */
function iconoTipoRed(string $tipo): string {
    switch (mb_strtolower(trim($tipo), 'UTF-8')) {
        case 'firewall':           return 'fa-shield-halved';
        case 'switch':             return 'fa-network-wired';
        case 'punto de acceso':    return 'fa-wifi';
        case 'router':             return 'fa-route';
        case 'antena':             return 'fa-satellite-dish';
        case 'monitoreo':          return 'fa-chart-line';
        case 'central telefónica': return 'fa-phone';
        case 'ups':                return 'fa-car-battery';
        default:                   return 'fa-server';
    }
}

/*
   Las sucursales del desplegable: las mismas de todo el sistema, más las que ya
   estén escritas en los equipos y no salgan en la lista (Vitacura, Treck Sta
   Rosa), para que no se pierdan al guardar.
*/
function sucursalesRed(PDO $pdo): array {
    $lista = SUCURSALES_RED;

    /* Para comparar sin que las mayúsculas cuenten: "Viña del mar" no tiene que
       aparecer como una sucursal aparte de "Viña del Mar". */
    $yaEsta = [];
    foreach ($lista as $suc) $yaEsta[mb_strtolower($suc, 'UTF-8')] = true;

    try {
        foreach ($pdo->query("SELECT DISTINCT sucursal FROM redes_equipos WHERE TRIM(COALESCE(sucursal,'')) <> ''") as $r) {
            $nombre = trim((string)$r['sucursal']);
            if ($nombre === '') continue;
            $clave = mb_strtolower($nombre, 'UTF-8');
            if (isset($yaEsta[$clave])) continue;
            $yaEsta[$clave] = true;
            $lista[] = $nombre;
        }
    } catch (Throwable $e) { /* con la lista de siempre alcanza */ }

    return $lista;
}

$mensaje = '';
$tipoMensaje = 'ok';

if (trim((string)($_GET['aviso'] ?? '')) !== '') {
    $mensaje = textoRed($_GET['aviso'], 300);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bloquearSiNoAdmin();
    $accion = $_POST['accion'] ?? '';

    if ($accion === 'guardar') {
        $id = (int)($_POST['id'] ?? 0);

        $datos = [
            'nombre'         => textoRed($_POST['nombre'] ?? '', 120),
            'tipo_equipo'    => textoRed($_POST['tipo_equipo'] ?? '', 50),
            /* Si eligió "Otro", la sucursal es la que escribió al lado. */
            'sucursal'       => textoRed($_POST['sucursal'] ?? '', 100) === '__otro__'
                                    ? textoRed($_POST['sucursal_otra'] ?? '', 100)
                                    : textoRed($_POST['sucursal'] ?? '', 100),
            'marca'          => textoRed($_POST['marca'] ?? '', 50),
            'modelo'         => textoRed($_POST['modelo'] ?? '', 100),
            'numero_serie'   => textoRed($_POST['numero_serie'] ?? '', 80),
            'firmware'       => textoRed($_POST['firmware'] ?? '', 60),
            'ip_gestion'     => textoRed($_POST['ip_gestion'] ?? '', 50),
            'url_acceso'     => textoRed($_POST['url_acceso'] ?? '', 255),
            'usuario_acceso' => textoRed($_POST['usuario_acceso'] ?? '', 80),
            'clave_acceso'   => textoRed($_POST['clave_acceso'] ?? '', 120),
            'observaciones'  => textoRed($_POST['observaciones'] ?? '', 255),
        ];

        /* El nivel no se pregunta: sale del tipo de equipo. */
        $datos['nivel'] = nivelPorTipoRed($datos['tipo_equipo']);

        $costoHardware = plataRed($_POST['costo_hardware'] ?? '');
        $costoLicencia = plataRed($_POST['costo_licencia'] ?? '');
        $venceLicencia = fechaRed($_POST['vencimiento_licencia'] ?? '');

        if ($datos['tipo_equipo'] === '' || $datos['sucursal'] === '') {
            $mensaje = 'Falta el tipo de equipo o la sucursal: son los dos datos con los que se ubica. ' .
                       'Si elegiste "Otro" en sucursal, tienes que escribir el nombre en el campo de al lado.';
            $tipoMensaje = 'bad';
        } else {
            try {
                if ($id > 0) {
                    $stmt = $pdo->prepare("
                        UPDATE redes_equipos SET
                            nombre = ?, tipo_equipo = ?, sucursal = ?, nivel = ?,
                            marca = ?, modelo = ?, numero_serie = ?, firmware = ?,
                            ip_gestion = ?, url_acceso = ?, usuario_acceso = ?, clave_acceso = ?,
                            observaciones = ?,
                            costo_hardware = ?, costo_licencia = ?, vencimiento_licencia = ?
                        WHERE id = ?
                    ");
                    $stmt->execute([
                        $datos['nombre'], $datos['tipo_equipo'], $datos['sucursal'], $datos['nivel'],
                        $datos['marca'], $datos['modelo'], $datos['numero_serie'], $datos['firmware'],
                        $datos['ip_gestion'], $datos['url_acceso'], $datos['usuario_acceso'], $datos['clave_acceso'],
                        $datos['observaciones'],
                        $costoHardware, $costoLicencia, $venceLicencia, $id
                    ]);
                    $guardado = $datos['nombre'] !== '' ? $datos['nombre'] : $datos['tipo_equipo'] . ' de ' . $datos['sucursal'];
                    header('Location: redes.php?aviso=' . rawurlencode('Guardado: ' . $guardado));
                    exit;
                }

                $stmt = $pdo->prepare("
                    INSERT INTO redes_equipos
                        (nombre, tipo_equipo, sucursal, nivel, marca, modelo, numero_serie, firmware,
                         ip_gestion, url_acceso, usuario_acceso, clave_acceso, observaciones,
                         costo_hardware, costo_licencia, vencimiento_licencia)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                ");
                $stmt->execute([
                    $datos['nombre'], $datos['tipo_equipo'], $datos['sucursal'], $datos['nivel'],
                    $datos['marca'], $datos['modelo'], $datos['numero_serie'], $datos['firmware'],
                    $datos['ip_gestion'], $datos['url_acceso'], $datos['usuario_acceso'], $datos['clave_acceso'],
                    $datos['observaciones'],
                    $costoHardware, $costoLicencia, $venceLicencia
                ]);
                $creado = $datos['nombre'] !== '' ? $datos['nombre'] : $datos['tipo_equipo'] . ' de ' . $datos['sucursal'];
                header('Location: redes.php?aviso=' . rawurlencode('Agregado: ' . $creado));
                exit;
            } catch (Throwable $e) {
                $mensaje = 'Error al guardar: ' . $e->getMessage();
                $tipoMensaje = 'bad';
            }
        }
    }

    if ($accion === 'eliminar') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            require_once 'papelera_lib.php';
            $st = $pdo->prepare("SELECT nombre, tipo_equipo, sucursal FROM redes_equipos WHERE id = ? LIMIT 1");
            $st->execute([$id]);
            $datosRed = $st->fetch(PDO::FETCH_ASSOC) ?: [];

            $etiqueta = trim((string)($datosRed['nombre'] ?? ''));
            if ($etiqueta === '') $etiqueta = trim((string)($datosRed['tipo_equipo'] ?? 'Equipo de red'));

            enviarAPapelera($pdo, 'redes', 'redes_equipos', $id, $etiqueta, (string)($datosRed['sucursal'] ?? ''));

            header('Location: redes.php?aviso=' . rawurlencode('Enviado a la papelera: ' . $etiqueta));
            exit;
        } catch (Throwable $e) {
            $mensaje = 'Error al eliminar: ' . $e->getMessage();
            $tipoMensaje = 'bad';
        }
    }
}

$q = trim((string)($_GET['q'] ?? ''));

/* El botón de arriba donde está parado: si no viene ninguno, se ven todos. */
$tipoFiltro = trim((string)($_GET['tipo'] ?? ''));

$where = [];
$params = [];

if ($tipoFiltro !== '') {
    $where[] = "tipo_equipo = ?";
    $params[] = $tipoFiltro;
}

if ($q !== '') {
    $where[] = "(nombre LIKE ? OR tipo_equipo LIKE ? OR sucursal LIKE ? OR marca LIKE ? OR modelo LIKE ?
                 OR ip_gestion LIKE ? OR numero_serie LIKE ? OR firmware LIKE ? OR url_acceso LIKE ?
                 OR observaciones LIKE ?)";
    /* Se suman, no se reemplazan: si además hay un tipo elegido arriba, su
       parámetro ya está en la lista. */
    $like = '%' . $q . '%';
    $params = array_merge($params, array_fill(0, 10, $like));
}

$sqlWhere = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
$stmt = $pdo->prepare("
    SELECT * FROM redes_equipos
    $sqlWhere
    ORDER BY nivel ASC, sucursal ASC, tipo_equipo ASC, id ASC
");
$stmt->execute($params);
$equiposRed = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* Cuántos hay de cada tipo, sin filtro: es el número de cada botón de arriba. */
$porTipoRed = [];
$totalRedes = 0;
try {
    foreach ($pdo->query("SELECT tipo_equipo, COUNT(*) n FROM redes_equipos GROUP BY tipo_equipo") as $r) {
        $porTipoRed[trim((string)$r['tipo_equipo'])] = (int)$r['n'];
        $totalRedes += (int)$r['n'];
    }
} catch (Throwable $e) { /* sin resumen */ }

$tiposRed = tiposDeEquipoRed($pdo);
$sucursalesLista = sucursalesRed($pdo);
$puedeEditar = esAdmin();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Red - Soporte IT</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/estilos.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root{--yellow:#ffc107;--black:#111;--bg:#f4f5f7;--line:#e5e7eb;--green:#16a34a;--red:#dc3545;}
        *{box-sizing:border-box}
        body{margin:0;background:var(--bg);color:#111;font-family:Arial,Helvetica,sans-serif;overflow:hidden}
        .main-content{height:100vh;background:var(--bg);display:flex;flex-direction:column;overflow:hidden}
        .content{height:100vh;overflow:hidden;padding:16px}
        .alerta{margin:0 0 14px;background:#fff;border:1px solid #d1fae5;border-left:6px solid var(--green);border-radius:8px;padding:12px 15px;font-weight:900;color:#065f46;box-shadow:0 5px 14px rgba(0,0,0,.04)}
        .alerta.bad{border-color:#fecaca;border-left-color:var(--red);color:#991b1b}
        .maestro{background:#fff;border:1px solid var(--line);border-radius:8px;box-shadow:0 6px 18px rgba(0,0,0,.04);overflow:hidden}
        .maestro-head{min-height:62px;background:#111;color:#fff;border-top:5px solid var(--yellow);display:flex;align-items:center;justify-content:space-between;gap:12px;padding:14px 18px}
        .maestro-title h2{margin:0;font-size:18px;text-transform:uppercase;font-weight:900;display:flex;gap:10px;align-items:center}
        .maestro-title span{display:block;margin-top:4px;font-size:12px;color:#d1d5db;font-weight:800}
        .toolbar{padding:14px 18px;background:#fff;border-bottom:1px solid var(--line)}
        .filters{display:grid;grid-template-columns:minmax(260px,1fr) auto;gap:10px;align-items:end}
        label{display:block;font-size:10px;font-weight:900;text-transform:uppercase;color:#555;margin-bottom:7px}
        .form-control{width:100%;height:40px;border:1px solid #d1d5db;border-radius:8px;padding:0 12px;font-weight:800;background:#fff;color:#111;outline:none}
        .form-control:focus{border-color:var(--yellow);box-shadow:0 0 0 3px rgba(255,193,7,.14)}
        .btn{height:38px;border:0;border-radius:8px;padding:0 13px;font-weight:900;text-transform:uppercase;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;gap:7px;font-size:11px;white-space:nowrap}
        .btn.yellow{background:var(--yellow);color:#111}.btn.dark{background:#111;color:#fff}
        .empty{padding:42px 28px;text-align:center;color:#666;font-weight:900}
        body.solo-lectura .admin-only{display:none!important}

        /* Los dos paneles, como en el resto del sistema. El maestro fijo ya no se
           muestra: la ficha entra por la derecha. */
        .page-dos-columnas{display:flex;gap:16px;align-items:stretch;height:calc(100vh - 32px);min-height:0}
        .page-dos-columnas .table-column{flex:1 1 auto;min-width:0;min-height:0;overflow:hidden}
        .page-dos-columnas .maestro{display:flex;flex-direction:column;height:100%;min-height:0;overflow:hidden}
        .page-dos-columnas .maestro-head,
        .page-dos-columnas .toolbar{flex:0 0 auto}
        .page-dos-columnas .table-wrap{flex:1 1 auto;min-height:0;overflow-y:auto;overflow-x:auto;scrollbar-gutter:stable}

        /* =========================================================
           LA GRILLA
           Un dato por celda, una línea por fila.
           ========================================================= */
        table{width:100%;border-collapse:collapse}
        /* El mínimo está medido sobre los 111 equipos cargados: alcanza para que se
           lean completos el nombre más largo (256px), el modelo más largo (137) y la
           dirección de acceso (251), que son los tres que se pasaban. Si la pantalla
           es más angosta aparece la barra de al lado: es mejor eso que cortar el dato
           que se necesita para entrar al equipo. */
        #redesTable{table-layout:fixed;min-width:1360px;font-size:12px}
        #redesTable thead{position:sticky;top:0;z-index:6}
        #redesTable thead th{
            background:#111;color:#fff;height:30px;padding:4px 8px;font-size:10px;font-weight:900;
            text-transform:uppercase;letter-spacing:.3px;text-align:left;border:1px solid #2b2b2b;
            border-bottom:2px solid var(--yellow);white-space:nowrap;
        }
        #redesTable tbody tr{background:#fff}
        #redesTable tbody tr:nth-child(even){background:#fafbfc}
        #redesTable tbody tr:hover td{background:#fff8e1}
        body.modo-admin #redesTable tbody tr{cursor:pointer}
        #redesTable tbody td{
            height:28px;padding:3px 8px;border:1px solid #e9edf2;vertical-align:middle;
            font-size:12px;font-weight:700;color:#111;white-space:nowrap;overflow:hidden;
            text-overflow:ellipsis;line-height:1.2;
        }
        #redesTable tbody td b{font-weight:900}
        #redesTable .mono{font-family:Consolas,monospace;font-weight:800;font-size:11px}
        #redesTable .vacio{color:#c4cad1;font-weight:700}
        #redesTable tbody .col-num{text-align:right;color:#9aa3ad;font-weight:700;background:#f4f6f8;padding-left:6px;padding-right:6px}
        #redesTable tbody tr:hover .col-num{background:#f3e7c0}
        #redesTable tbody tr.fila-en-maestro td{background:#fff8e1;box-shadow:inset 0 0 0 1px var(--yellow)}

        /* La dirección con que se entra al equipo: se ve en el listado y se aprieta
           directo, sin abrir la ficha. */
        .link-acceso{
            font-family:Consolas,monospace;font-size:11px;font-weight:800;color:#0b5ed7;
            text-decoration:underline;text-decoration-color:#9dc1f5;text-underline-offset:2px;
        }
        .link-acceso:hover{color:#0a58ca;text-decoration-color:#0a58ca;background:#e7f0ff}
        .obs-extra{margin-left:7px;color:#6b7280;font-weight:700}

        /* Una franja de color al costado según qué es el equipo. */
        #redesTable tbody tr.nivel-1 .col-num{box-shadow:inset 4px 0 0 #38bdf8}
        #redesTable tbody tr.nivel-2 .col-num{box-shadow:inset 4px 0 0 var(--red)}
        #redesTable tbody tr.nivel-3 .col-num{box-shadow:inset 4px 0 0 var(--yellow)}
        #redesTable tbody tr.nivel-4 .col-num{box-shadow:inset 4px 0 0 var(--green)}

        /* =========================================================
           LOS BOTONES DE TIPO, ARRIBA DEL LISTADO
           Uno por tipo de equipo, con cuántos hay. El que está apretado manda:
           filtra el listado y decide de qué tipo nace el equipo nuevo.
           ========================================================= */
        .tipos-red{
            display:flex;flex-wrap:wrap;gap:7px;padding:12px 18px 0;background:#fff;
        }
        .pastilla-tipo{
            display:inline-flex;align-items:center;gap:6px;border:1px solid var(--line);
            background:#fff;color:#475569;border-radius:8px;padding:6px 9px;
            font-size:10.5px;font-weight:900;text-transform:uppercase;letter-spacing:.2px;
            text-decoration:none;white-space:nowrap;cursor:pointer;transition:.15s ease;
        }
        .pastilla-tipo i{color:#94a3b8;font-size:10.5px}
        .pastilla-tipo b{
            background:#eef2f7;color:#334155;border-radius:999px;padding:1px 6px;
            font-size:9.5px;font-weight:900;
        }
        .pastilla-tipo:hover{border-color:var(--yellow);color:#111}
        .pastilla-tipo.activa{background:#111;color:var(--yellow);border-color:#111}
        .pastilla-tipo.activa i{color:var(--yellow)}
        .pastilla-tipo.activa b{background:var(--yellow);color:#111}
        /* Los tipos que todavía no tienen ningún equipo se ven apagados, pero se
           pueden apretar: es la forma de cargar el primero de ese tipo. */
        .pastilla-tipo.vacia{color:#9aa3ad;border-style:dashed}
        .pastilla-tipo.vacia b{background:#f4f6f8;color:#9aa3ad}
        .pastilla-tipo.vacia.activa{color:var(--yellow);border-style:solid}

        .red-titulo-acciones{margin-left:auto;display:flex;gap:8px;align-items:center}
        .btn-nuevo-red{
            height:34px;border:1px solid #111;border-radius:8px;background:#111;color:var(--yellow);
            font-family:inherit;font-size:11px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;
            padding:0 14px;cursor:pointer;display:inline-flex;align-items:center;gap:8px;white-space:nowrap;
        }
        .btn-nuevo-red:hover{background:var(--yellow);color:#111}

        /* =========================================================
           LA FICHA DEL EQUIPO DE RED
           ========================================================= */
        .panel-red{
            position:fixed;top:0;right:0;bottom:0;width:min(700px,54vw);background:#f3f5f8;
            border-left:1px solid #d7dde5;box-shadow:-18px 0 40px rgba(0,0,0,.18);
            z-index:1400;display:none;flex-direction:column;
        }
        .panel-red.abierto{display:flex}
        .panel-red-head{
            flex:0 0 auto;background:#111;border-bottom:3px solid var(--yellow);padding:14px 18px;
            display:flex;align-items:center;justify-content:space-between;gap:12px;
        }
        .panel-red-quien{display:flex;align-items:center;gap:13px;min-width:0}
        .panel-red-icono{
            flex:0 0 auto;width:46px;height:46px;border-radius:999px;background:var(--yellow);color:#111;
            display:inline-flex;align-items:center;justify-content:center;font-size:18px;
        }
        .panel-red-head h2{margin:0;font-size:18px;font-weight:900;color:#fff;line-height:1.15}
        .panel-red-head .sub{display:block;margin-top:3px;font-size:11px;font-weight:800;color:#cbd5e1}
        .red-accion-borrar{
            margin-top:6px;background:none;border:0;padding:0;font-family:inherit;font-size:11px;
            font-weight:900;color:#ff9b9b;cursor:pointer;display:inline-flex;align-items:center;gap:6px;
        }
        .red-accion-borrar:hover:not(:disabled){color:#fff;text-decoration:underline}
        .red-accion-borrar:disabled{color:#6b7280;cursor:default}
        .panel-red-cerrar{background:none;border:0;color:#fff;font-size:30px;line-height:1;cursor:pointer;padding:0 4px}
        .panel-red-cerrar:hover{color:var(--yellow)}

        #formFichaRed{flex:1 1 auto;min-height:0;display:flex;flex-direction:column}
        .panel-red-cuerpo{flex:1 1 auto;min-height:0;overflow-y:auto;padding:18px}
        .panel-red-pie{flex:0 0 auto;display:flex;gap:9px;padding:12px 18px;border-top:1px solid var(--line);background:#fff}
        .btn-red-guardar,.btn-red-cancelar{
            height:34px;border-radius:6px;padding:0 16px;font-family:inherit;font-size:12.5px;
            font-weight:800;cursor:pointer;white-space:nowrap;
        }
        .btn-red-guardar{border:1px solid #111;background:#111;color:var(--yellow)}
        .btn-red-guardar:hover{background:var(--yellow);border-color:var(--yellow);color:#111}
        .btn-red-cancelar{border:1px solid #cfd6de;background:#fff;color:#4b5563}
        .btn-red-cancelar:hover{background:#f3f5f8;color:#111}

        .red-grupo{background:#fff;border:1px solid var(--line);border-radius:12px;padding:14px 16px;margin-bottom:13px}
        .red-grupo-titulo{
            margin:0 0 12px;font-size:11px;font-weight:900;text-transform:uppercase;letter-spacing:.5px;
            color:#111;border-left:4px solid var(--yellow);padding-left:9px;
        }
        .red-datos{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px 18px}
        .red-dato{min-width:0}
        .red-dato.ancho{grid-column:1 / -1}
        .red-dato .rotulo{
            display:block;font-size:10px;font-weight:900;text-transform:uppercase;letter-spacing:.4px;
            color:#6b7684;margin-bottom:3px;
        }
        /* La casilla escrita a mano ocupa el mismo lugar que tenía el desplegable. */
        .red-dato .caja-otro{display:flex;gap:7px;align-items:stretch}
        .red-dato .caja-otro input{flex:1 1 auto;min-width:0;border-color:var(--yellow);background:#fffdf5}
        .red-dato input,.red-dato select{
            width:100%;height:40px;border:1px solid #d5dae1;border-radius:8px;padding:0 11px;
            font-size:13px;font-weight:800;color:#111;background:#fff;outline:none;font-family:inherit;
        }
        .red-dato input:focus,.red-dato select:focus{border-color:var(--yellow);box-shadow:0 0 0 3px rgba(255,193,7,.18)}
        .red-dato .mono-campo{font-family:Consolas,monospace}
        .red-dato .pista{display:block;margin-top:4px;font-size:10.5px;font-weight:800;color:#8a939d}

        /* Los campos con un botón al lado: la URL se abre y la clave se copia. */
        .red-con-boton{display:flex;gap:7px;align-items:stretch}
        .red-con-boton input{flex:1 1 auto;min-width:0}
        .btn-mini-red{
            flex:0 0 auto;height:40px;padding:0 12px;border:1px solid #cfd6de;border-radius:8px;
            background:#fff;color:#374151;font-family:inherit;font-size:11px;font-weight:900;
            text-transform:uppercase;cursor:pointer;white-space:nowrap;text-decoration:none;
            display:inline-flex;align-items:center;gap:6px;
        }
        .btn-mini-red:hover{background:#111;border-color:#111;color:var(--yellow)}

        @media (max-width:1100px){
            .panel-red{width:100%}
            .red-datos{grid-template-columns:minmax(0,1fr)}
        }
        @media (max-width:700px){
            .content{padding:12px}
            .maestro-head{align-items:flex-start;flex-direction:column}
            .filters{grid-template-columns:1fr}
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
        <div class="table-column">
        <section class="maestro">
            <div class="maestro-head">
                <div class="maestro-title">
                    <h2><i class="fas fa-network-wired"></i> Inventario de Red</h2>
                    <span>
                        <?php if ($tipoFiltro !== ''): ?>
                            <?= count($equiposRed) ?> de <?= (int)$totalRedes ?> equipo(s) · viendo <?= h(mb_strtolower($tipoFiltro, 'UTF-8')) ?>
                        <?php else: ?>
                            <?= count($equiposRed) ?> equipo(s) en total
                        <?php endif; ?>
                    </span>
                </div>
                <?php if ($puedeEditar): ?>
                    <div class="red-titulo-acciones">
                        <?php /* Carga por archivo: compara el Excel con lo que ya está y
                                 agrega solo los que faltan. */ ?>
                        <a class="btn-nuevo-red" href="redes_carga.php" style="text-decoration:none;">
                            <i class="fas fa-file-csv"></i> Cargar del Excel
                        </a>
                        <?php /* El equipo nuevo nace del tipo donde estés parado, así no hay
                                 que elegir el tipo ni el nivel. */ ?>
                        <button type="button" class="btn-nuevo-red" onclick="nuevaFichaRed()">
                            <i class="fas fa-plus"></i>
                            <?= $tipoFiltro !== '' ? 'Nuevo ' . h(mb_strtolower($tipoFiltro, 'UTF-8')) : 'Nuevo equipo' ?>
                        </button>
                    </div>
                <?php endif; ?>
            </div>

            <?php /*
               LOS BOTONES DE ARRIBA, UNO POR TIPO
               Se aprieta uno y el listado queda con esos equipos nomás. Y lo
               importante: el botón "Nuevo" de al lado crea el equipo de ese
               tipo, así no hay que llenar el tipo a mano.
            */ ?>
            <div class="tipos-red">
                <a class="pastilla-tipo <?= $tipoFiltro === '' ? 'activa' : '' ?>"
                   href="redes.php<?= $q !== '' ? '?q=' . urlencode($q) : '' ?>">
                    <i class="fas fa-layer-group"></i> Todos
                    <b><?= (int)$totalRedes ?></b>
                </a>
                <?php foreach ($tiposRed as $tipoBoton): ?>
                    <?php $nTipo = (int)($porTipoRed[$tipoBoton] ?? 0); ?>
                    <a class="pastilla-tipo <?= $tipoFiltro === $tipoBoton ? 'activa' : '' ?> <?= $nTipo === 0 ? 'vacia' : '' ?>"
                       href="redes.php?tipo=<?= urlencode($tipoBoton) ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>">
                        <i class="fas <?= h(iconoTipoRed($tipoBoton)) ?>"></i> <?= h(etiquetaTipoRed($tipoBoton)) ?>
                        <b><?= $nTipo ?></b>
                    </a>
                <?php endforeach; ?>
            </div>

            <div class="toolbar">
                <form method="GET" class="filters">
                    <?php /* El tipo elegido arriba viaja con la búsqueda, para no perderlo. */ ?>
                    <?php if ($tipoFiltro !== ''): ?>
                        <input type="hidden" name="tipo" value="<?= h($tipoFiltro) ?>">
                    <?php endif; ?>
                    <div>
                        <label>Buscar</label>
                        <input class="form-control" type="text" name="q" value="<?= h($q) ?>"
                               placeholder="Nombre, sucursal, IP, serie, modelo o firmware...">
                    </div>
                    <button type="submit" class="btn dark"><i class="fas fa-search"></i> Filtrar</button>
                </form>
            </div>

            <div class="table-wrap">
                <?php if (!$equiposRed): ?>
                    <div class="empty">
                        <?= $q !== '' ? 'No hay equipos de red que calcen con la búsqueda.' : 'Todavía no hay equipos de red cargados. Usa "Cargar del Excel" o "Nuevo equipo".' ?>
                    </div>
                <?php else: ?>
                <table id="redesTable">
                    <thead>
                        <tr>
                            <?php /* El reparto va todo en porcentajes y suma 100: si se deja una
                                     columna en píxeles, ella se queda con todo lo que sobra y el
                                     "#" termina más ancho que la sucursal. Está medido con los
                                     datos reales: el nombre más largo pide 166px y la serie 126. */ ?>
                            <?php /* La última columna es la más ancha porque ahí va la dirección
                                     con que se entra al equipo, igual que en el Excel: es el dato
                                     que se necesita a mano y antes había que abrir la ficha para
                                     verlo. */ ?>
                            <th class="col-num" style="width:2.5%;">#</th>
                            <th style="width:19.5%;">Nombre</th>
                            <th style="width:8%;">Tipo</th>
                            <th style="width:7%;">Sucursal</th>
                            <th style="width:5%;">Marca</th>
                            <th style="width:10%;">Modelo</th>
                            <th style="width:7.2%;">IP de gestión</th>
                            <th style="width:9%;">N° de serie</th>
                            <th style="width:6.8%;">Versión</th>
                            <th style="width:22.5%;">Observaciones</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php $filaNumRed = 0; ?>
                    <?php foreach ($equiposRed as $eq):
                        $filaNumRed++;
                        $jsonEdit = [
                            'id'             => (int)$eq['id'],
                            'nombre'         => $eq['nombre'] ?? '',
                            'tipo_equipo'    => $eq['tipo_equipo'] ?? '',
                            'sucursal'       => $eq['sucursal'] ?? '',
                            'nivel'          => (int)($eq['nivel'] ?? 2),
                            'marca'          => $eq['marca'] ?? '',
                            'modelo'         => $eq['modelo'] ?? '',
                            'numero_serie'   => $eq['numero_serie'] ?? '',
                            'firmware'       => $eq['firmware'] ?? '',
                            'ip_gestion'     => $eq['ip_gestion'] ?? '',
                            'url_acceso'     => $eq['url_acceso'] ?? '',
                            'usuario_acceso' => $eq['usuario_acceso'] ?? '',
                            'clave_acceso'   => $eq['clave_acceso'] ?? '',
                            'observaciones'  => $eq['observaciones'] ?? '',
                            'costo_hardware' => $eq['costo_hardware'] ?? '',
                            'costo_licencia' => $eq['costo_licencia'] ?? '',
                            'vencimiento_licencia' => $eq['vencimiento_licencia'] ?? '',
                        ];
                        $vacioRed  = '<span class="vacio">—</span>';
                        $nombreRed = trim((string)($eq['nombre'] ?? ''));
                        $tipoRed   = trim((string)($eq['tipo_equipo'] ?? ''));
                        $sucRed    = trim((string)($eq['sucursal'] ?? ''));
                        $marcaRed  = trim((string)($eq['marca'] ?? ''));
                        $modeloRed = trim((string)($eq['modelo'] ?? ''));
                        $ipRed     = trim((string)($eq['ip_gestion'] ?? ''));
                        $serieRed  = trim((string)($eq['numero_serie'] ?? ''));
                        $fwRed     = trim((string)($eq['firmware'] ?? ''));
                        $obsRed    = trim((string)($eq['observaciones'] ?? ''));
                        $urlRed    = trim((string)($eq['url_acceso'] ?? ''));
                        $nivelRed  = (int)($eq['nivel'] ?? 2);

                        /* La dirección se muestra sin el "https://" adelante: ocupa
                           menos y se lee igual. El link completo va en el title y es
                           el que se abre. */
                        $urlCorta = preg_replace('#^https?://#i', '', $urlRed);
                        $urlIr    = $urlRed !== '' && !preg_match('#^https?://#i', $urlRed) ? 'https://' . $urlRed : $urlRed;
                    ?>
                        <tr data-red-id="<?= (int)$eq['id'] ?>" class="nivel-<?= $nivelRed ?>"
                            <?php if ($puedeEditar): ?>data-record='<?= h(json_encode($jsonEdit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_APOS)) ?>' onclick="abrirFichaRed(this)" title="Aprieta la fila para ver y editar este equipo"<?php endif; ?>>
                            <td class="col-num"><?= (int)$filaNumRed ?></td>
                            <td title="<?= h($nombreRed) ?>"><?= $nombreRed !== '' ? '<b>' . h($nombreRed) . '</b>' : $vacioRed ?></td>
                            <td title="<?= h($tipoRed) ?>"><?= $tipoRed !== '' ? h($tipoRed) : $vacioRed ?></td>
                            <td title="<?= h($sucRed) ?>"><?= $sucRed !== '' ? h($sucRed) : $vacioRed ?></td>
                            <td title="<?= h($marcaRed) ?>"><?= $marcaRed !== '' ? h($marcaRed) : $vacioRed ?></td>
                            <td title="<?= h($modeloRed) ?>"><?= $modeloRed !== '' ? h($modeloRed) : $vacioRed ?></td>
                            <td title="<?= h($ipRed) ?>"><?= $ipRed !== '' ? '<span class="mono">' . h($ipRed) . '</span>' : $vacioRed ?></td>
                            <td title="<?= h($serieRed) ?>"><?= $serieRed !== '' ? '<span class="mono">' . h($serieRed) . '</span>' : $vacioRed ?></td>
                            <td title="<?= h($fwRed) ?>"><?= $fwRed !== '' ? '<span class="mono">' . h($fwRed) . '</span>' : $vacioRed ?></td>
                            <?php /* El link se puede apretar sin que se abra la ficha: el
                                     stopPropagation corta el clic de la fila. */ ?>
                            <td title="<?= h(trim($urlRed . ' ' . $obsRed)) ?>">
                                <?php if ($urlRed !== ''): ?>
                                    <a class="link-acceso" href="<?= h($urlIr) ?>" target="_blank" rel="noopener"
                                       onclick="event.stopPropagation();"
                                       title="Abrir <?= h($urlIr) ?> en una pestaña nueva"><?= h($urlCorta) ?></a>
                                    <?php if ($obsRed !== ''): ?>
                                        <span class="obs-extra"><?= h($obsRed) ?></span>
                                    <?php endif; ?>
                                <?php elseif ($obsRed !== ''): ?>
                                    <?= h($obsRed) ?>
                                <?php else: ?>
                                    <?= $vacioRed ?>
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
    </section>
</main>

<?php if ($puedeEditar): ?>
<aside id="panelRed" class="panel-red" aria-hidden="true">
    <div class="panel-red-head">
        <div class="panel-red-quien">
            <span class="panel-red-icono"><i class="fas fa-shield-halved"></i></span>
            <div>
                <h2 id="redFichaNombre">Ficha del equipo</h2>
                <span class="sub" id="redFichaSub"></span>
                <button type="submit" class="red-accion-borrar" id="redFichaBorrar"
                        form="formFichaRed" name="accion" value="eliminar" formnovalidate
                        onclick="return confirm('¿Enviar este equipo de red a la papelera?');">
                    <i class="fas fa-trash"></i> Eliminar equipo
                </button>
            </div>
        </div>
        <button type="button" class="panel-red-cerrar" onclick="cerrarFichaRed()" title="Cerrar la ficha (Esc)">&times;</button>
    </div>

    <form method="POST" id="formFichaRed" autocomplete="off" onsubmit="return confirmarGuardarFichaRed(event)">
        <input type="hidden" name="id" id="redf_id">
        <div class="panel-red-cuerpo" id="redPanelCuerpo"></div>
        <div class="panel-red-pie">
            <button type="submit" class="btn-red-guardar" name="accion" value="guardar">Guardar cambios</button>
            <button type="button" class="btn-red-cancelar" onclick="cerrarFichaRed()">Cancelar cambios</button>
        </div>
    </form>
</aside>
<?php endif; ?>

<script>
/* Las listas que llenan los desplegables de la ficha. */
const TIPOS_RED = <?= json_encode($tiposRed, JSON_UNESCAPED_UNICODE) ?>;
const SUCURSALES_RED = <?= json_encode($sucursalesLista, JSON_UNESCAPED_UNICODE) ?>;
/* El tipo del botón que está apretado arriba: de ese tipo nace el equipo nuevo. */
const TIPO_ACTIVO_RED = <?= json_encode($tipoFiltro, JSON_UNESCAPED_UNICODE) ?>;

function escaparRed(v){
    return String(v == null ? '' : v).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
}

/* Un campo de texto de la ficha. */
function campoRed(rotulo, nombre, valor, opciones){
    const o = opciones || {};
    const id = 'redf_' + nombre;
    const control =
        '<input type="' + (o.tipo || 'text') + '" name="' + nombre + '" id="' + id + '"' +
        ' class="' + (o.mono ? 'mono-campo' : '') + '"' +
        ' value="' + escaparRed(String(valor ?? '').trim()) + '"' +
        ' placeholder="' + escaparRed(o.pista || '') + '"' +
        (o.requerido ? ' required' : '') + '>';

    const cuerpo = o.boton
        ? '<div class="red-con-boton">' + control + o.boton + '</div>'
        : control;

    return '<div class="red-dato' + (o.ancho ? ' ancho' : '') + '">' +
           '<label class="rotulo" for="' + id + '">' + escaparRed(rotulo) + '</label>' + cuerpo +
           (o.ayuda ? '<span class="pista">' + escaparRed(o.ayuda) + '</span>' : '') +
           '</div>';
}

/*
   Un desplegable. Si el valor guardado no está en la lista se agrega, para no
   perder lo que ya estaba escrito (Vitacura, Treck Sta Rosa).

   Con opts.otro se le suma al final la opción "Otro", que abre un campo para
   escribir el nombre a mano.
*/
function listaRed(rotulo, nombre, valor, opciones, opts){
    const o = opts || {};
    const id = 'redf_' + nombre;
    const actual = String(valor ?? '').trim();
    const items = Array.isArray(opciones) ? opciones.slice() : [];

    let html = '<option value="">— Seleccionar —</option>';
    let encontrado = false;
    items.forEach(op => {
        const v = typeof op === 'object' ? String(op.valor) : String(op);
        const t = typeof op === 'object' ? String(op.texto) : String(op);
        const sel = v.toLowerCase() === actual.toLowerCase();
        if (sel) encontrado = true;
        html += '<option value="' + escaparRed(v) + '"' + (sel ? ' selected' : '') + '>' + escaparRed(t) + '</option>';
    });
    if (actual !== '' && !encontrado) {
        html += '<option value="' + escaparRed(actual) + '" selected>' + escaparRed(actual) + ' (como estaba escrito)</option>';
    }
    if (o.otro) {
        html += '<option value="__otro__">Otro (escribir el nombre)</option>';
    }

    /*
       Al elegir "Otro" el desplegable se va y en su mismo lugar queda la casilla
       para escribir: no se agrega un campo abajo, es la misma. El botón "Lista"
       devuelve el desplegable.
    */
    const campoOtro = o.otro
        ? '<div class="caja-otro" id="' + id + '_caja" style="display:none;">' +
          '<input type="text" name="' + nombre + '_otra" id="' + id + '_otra" class="campo-otro" ' +
          'placeholder="Escribe el nombre de la sucursal" maxlength="100" autocomplete="off">' +
          '<button type="button" class="btn-mini-red" onclick="volverALaLista(\'' + id + '\')" ' +
          'title="Volver a elegir de la lista"><i class="fas fa-list"></i> Lista</button>' +
          '</div>'
        : '';

    return '<div class="red-dato' + (o.ancho ? ' ancho' : '') + '">' +
           '<label class="rotulo" for="' + id + '">' + escaparRed(rotulo) + '</label>' +
           '<select name="' + nombre + '" id="' + id + '"' + (o.requerido ? ' required' : '') +
           (o.otro ? ' onchange="mostrarCampoOtro(this)"' : '') + '>' + html + '</select>' +
           campoOtro +
           (o.ayuda ? '<span class="pista">' + escaparRed(o.ayuda) + '</span>' : '') +
           '</div>';
}

/*
   Se eligió "Otro": el desplegable se esconde y en su lugar queda la casilla
   para escribir, con el foco puesto ahí. El desplegable sigue en el formulario
   escondido con el valor "__otro__", que es lo que le dice al servidor que la
   sucursal es la escrita.
*/
function mostrarCampoOtro(select){
    const caja = document.getElementById(select.id + '_caja');
    const campo = document.getElementById(select.id + '_otra');
    if (!caja || !campo) return;
    if (select.value !== '__otro__') return;

    select.style.display = 'none';
    caja.style.display = 'flex';
    campo.required = true;
    campo.focus();
}

/* El botón "Lista": vuelve el desplegable y borra lo escrito. */
function volverALaLista(idSelect){
    const select = document.getElementById(idSelect);
    const caja = document.getElementById(idSelect + '_caja');
    const campo = document.getElementById(idSelect + '_otra');
    if (!select || !caja || !campo) return;

    campo.value = '';
    campo.required = false;
    caja.style.display = 'none';
    select.style.display = 'block';
    select.value = '';
    select.focus();
}

function pintarFichaRed(d){
    const datos = d || {};
    document.getElementById('redf_id').value = datos.id || '';

    document.getElementById('redPanelCuerpo').innerHTML =
        '<div class="red-grupo"><h3 class="red-grupo-titulo">Qué es y dónde está</h3><div class="red-datos">' +
        campoRed('Nombre del equipo', 'nombre', datos.nombre, {ancho: true, pista: 'Ej: FW-Treck-LosAngeles'}) +
        listaRed('Tipo de equipo', 'tipo_equipo', datos.tipo_equipo, TIPOS_RED, {requerido: true}) +
        listaRed('Sucursal', 'sucursal', datos.sucursal, SUCURSALES_RED, {requerido: true, otro: true}) +
        '</div></div>' +

        '<div class="red-grupo"><h3 class="red-grupo-titulo">El equipo</h3><div class="red-datos">' +
        campoRed('Marca', 'marca', datos.marca, {pista: 'Ej: Fortinet'}) +
        campoRed('Modelo', 'modelo', datos.modelo, {pista: 'Ej: FG-40F'}) +
        campoRed('Número de serie', 'numero_serie', datos.numero_serie, {mono: true, pista: 'Ej: FGT40FTK2309AAAN'}) +
        campoRed('Versión de firmware', 'firmware', datos.firmware, {mono: true, pista: 'Ej: 7.4.12'}) +
        '</div></div>' +

        '<div class="red-grupo"><h3 class="red-grupo-titulo">Cómo se entra</h3><div class="red-datos">' +
        campoRed('IP de gestión', 'ip_gestion', datos.ip_gestion, {mono: true, pista: 'Ej: 10.100.17.1'}) +
        campoRed('Dirección web de acceso', 'url_acceso', datos.url_acceso, {
            ancho: true, mono: true, pista: 'Ej: https://treck.losangeles1.fortiddns.com:10443',
            boton: '<button type="button" class="btn-mini-red" onclick="abrirUrlRed()"><i class="fas fa-up-right-from-square"></i> Abrir</button>'
        }) +
        campoRed('Usuario', 'usuario_acceso', datos.usuario_acceso, {pista: 'Ej: SoporteTreck'}) +
        campoRed('Clave', 'clave_acceso', datos.clave_acceso, {
            pista: 'La clave con que se entra',
            boton: '<button type="button" class="btn-mini-red" onclick="copiarClaveRed()"><i class="fas fa-copy"></i> Copiar</button>'
        }) +
        campoRed('Observaciones', 'observaciones', datos.observaciones, {
            ancho: true,
            pista: 'Ej: Rack Principal, o de qué switch y puerto cuelga',
            ayuda: 'Lo que venía en la columna Observaciones del Excel: dónde está puesto o a qué switch está conectado.'
        }) +
        '</div></div>' +

        '<div class="red-grupo"><h3 class="red-grupo-titulo">Costos y licencia</h3><div class="red-datos">' +
        campoRed('Costo del equipo', 'costo_hardware', formatearPlataRed(datos.costo_hardware), {pista: 'Ej: 650.000'}) +
        campoRed('Costo de la licencia', 'costo_licencia', formatearPlataRed(datos.costo_licencia), {pista: 'Ej: 250.000'}) +
        campoRed('La licencia vence el', 'vencimiento_licencia', fechaParaCampoRed(datos.vencimiento_licencia), {tipo: 'date'}) +
        '</div></div>';
}

/* La base guarda 650000.00; en pantalla se escribe sin los decimales de más. */
function formatearPlataRed(valor){
    const txt = String(valor ?? '').trim();
    if (txt === '' || txt === '0.00') return '';
    const n = parseFloat(txt);
    if (isNaN(n)) return txt;
    return n.toLocaleString('es-CL', {maximumFractionDigits: 0});
}

function fechaParaCampoRed(valor){
    const txt = String(valor ?? '').trim();
    return /^\d{4}-\d{2}-\d{2}/.test(txt) ? txt.slice(0, 10) : '';
}

function abrirUrlRed(){
    const campo = document.getElementById('redf_url_acceso');
    let url = campo ? campo.value.trim() : '';
    if (url === ''){ alert('Este equipo no tiene dirección web guardada.'); return; }
    if (!/^https?:\/\//i.test(url)) url = 'https://' + url;
    window.open(url, '_blank', 'noopener');
}

function copiarClaveRed(){
    const campo = document.getElementById('redf_clave_acceso');
    if (!campo || campo.value.trim() === ''){ alert('Este equipo no tiene clave guardada.'); return; }
    campo.select();
    try {
        navigator.clipboard ? navigator.clipboard.writeText(campo.value) : document.execCommand('copy');
    } catch (e) {
        document.execCommand('copy');
    }
}

function marcarFilaRed(id){
    document.querySelectorAll('#redesTable tbody tr.fila-en-maestro')
        .forEach(tr => tr.classList.remove('fila-en-maestro'));
    const clave = String(id || '').trim();
    if (clave === '') return;
    const fila = document.querySelector('#redesTable tbody tr[data-red-id="' + clave + '"]');
    if (fila) fila.classList.add('fila-en-maestro');
}

function abrirFichaRed(fila){
    const panel = document.getElementById('panelRed');
    if (!panel) return;
    const datos = JSON.parse(fila.dataset.record || '{}');

    document.getElementById('redFichaNombre').textContent =
        datos.nombre || ((datos.tipo_equipo || 'Equipo') + ' de ' + (datos.sucursal || 'sin sucursal'));
    document.getElementById('redFichaSub').textContent =
        [datos.tipo_equipo, datos.sucursal, datos.ip_gestion].filter(Boolean).join(' · ');

    const borrar = document.getElementById('redFichaBorrar');
    if (borrar) borrar.disabled = false;

    pintarFichaRed(datos);
    marcarFilaRed(datos.id);
    panel.classList.add('abierto');
    panel.setAttribute('aria-hidden', 'false');
}

/*
   Un equipo nuevo. Nace del tipo del botón que está apretado arriba: si estás
   viendo los puntos de acceso, el equipo nuevo ya viene como punto de acceso. Así
   no hay que elegir el tipo, y el nivel en la red sale del tipo solo.
*/
function nuevaFichaRed(){
    const panel = document.getElementById('panelRed');
    if (!panel) return;

    const tipoActivo = TIPO_ACTIVO_RED;

    document.getElementById('redFichaNombre').textContent =
        tipoActivo !== '' ? (tipoActivo + ' nuevo') : 'Equipo de red nuevo';
    document.getElementById('redFichaSub').textContent =
        tipoActivo !== '' ? 'Ya viene marcado como ' + tipoActivo.toLowerCase() + '. Llena el resto y guarda.'
                          : 'Llena los datos y aprieta Guardar cambios';
    const borrar = document.getElementById('redFichaBorrar');
    if (borrar) borrar.disabled = true;

    /* La marca se sugiere sola según el tipo: los firewall son Fortinet y los
       puntos de acceso y switches, Unifi. Se puede cambiar. */
    const marcaSugerida = {
        'Firewall': 'Fortinet',
        'Punto de acceso': 'Unifi',
        'Switch': 'Unifi',
    }[tipoActivo] || '';

    pintarFichaRed({tipo_equipo: tipoActivo, marca: marcaSugerida});
    marcarFilaRed('');
    panel.classList.add('abierto');
    panel.setAttribute('aria-hidden', 'false');

    const nombre = document.getElementById('redf_nombre');
    if (nombre) nombre.focus();
}

function cerrarFichaRed(){
    const panel = document.getElementById('panelRed');
    if (!panel) return;
    panel.classList.remove('abierto');
    panel.setAttribute('aria-hidden', 'true');
    marcarFilaRed('');
}

function confirmarGuardarFichaRed(event){
    const boton = event.submitter;
    if (boton && boton.value === 'eliminar') return true;

    const nombre = document.getElementById('redf_nombre');
    const suc = document.getElementById('redf_sucursal');
    const sucOtra = document.getElementById('redf_sucursal_otra');
    const quien = (nombre && nombre.value.trim()) ? nombre.value.trim() : 'este equipo';

    /* Si eligió "Otro", en el aviso se muestra lo que escribió, no el código. */
    let dondeVa = suc ? suc.value : '';
    if (dondeVa === '__otro__') dondeVa = sucOtra ? sucOtra.value.trim() : '';
    if (dondeVa === '') dondeVa = 'sin elegir';

    if (!confirm('¿Guardar los cambios de ' + quien + '?\n\nSucursal: ' + dondeVa)){
        event.preventDefault();
        return false;
    }
    return true;
}

document.addEventListener('keydown', function(e){
    if (e.key === 'Escape') cerrarFichaRed();
});
</script>
</body>
</html>
