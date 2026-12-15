<?php
/*
   INVENTARIO
   Junta en una sola pantalla los maestros que antes estaban repartidos en el
   menú: usuarios, equipos, impresoras, remotos, chips y cámaras. Se aprieta una
   pestaña arriba y abajo aparece esa sección, igual que en Control de
   facturas/compras.

   Cada sección es la MISMA página de siempre, cargada dentro de un marco. No se
   copia nada: si mañana se arregla algo en equipos.php, acá se ve arreglado. El
   menú de la izquierda no se repite porque sidebar.php se esconde solo cuando
   detecta que está dentro de un marco.

   Para agregar una sección nueva basta con sumarla al arreglo $seccionesInv.
*/
require 'conexion.php';
require 'auth.php';

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

/* Las secciones, en el orden en que se muestran. */
$seccionesInv = [
    'usuarios' => [
        'titulo'  => 'Usuarios',
        'icono'   => 'fa-users',
        'archivo' => 'usuarios.php',
        'ayuda'   => 'Las personas: área, sucursal, correo y su equipo. Se aprieta una fila y se edita en el maestro.',
    ],
    'equipos' => [
        'titulo'  => 'Equipos / PC',
        'icono'   => 'fa-desktop',
        'archivo' => 'equipos.php',
        'ayuda'   => 'Los computadores: MAC, usuario asignado, especificaciones y estado.',
    ],
    'impresoras' => [
        'titulo'  => 'Impresoras',
        'icono'   => 'fa-print',
        'archivo' => 'impresoras.php',
        'ayuda'   => 'Las impresoras por sucursal, con su contador, tóner y vida útil.',
    ],
    'remotos' => [
        'titulo'  => 'Remotos',
        'icono'   => 'fa-laptop-code',
        'archivo' => 'remotos.php',
        'ayuda'   => 'Los accesos al Terminal Server: usuario, servidor y licencia SAP.',
    ],
    'anexos' => [
        'titulo'  => 'Anexos',
        'icono'   => 'fa-phone',
        'archivo' => 'anexos.php',
        'ayuda'   => 'Los anexos telefonicos: el catalogo completo, en que sucursal esta cada uno y quien lo tiene.',
    ],
    'chips' => [
        'titulo'  => 'Chips',
        'icono'   => 'fa-sim-card',
        'archivo' => 'chips.php',
        'ayuda'   => 'Las líneas móviles y a quién está entregada cada una.',
    ],
    'camaras' => [
        'titulo'  => 'Cámaras',
        'icono'   => 'fa-video',
        'archivo' => 'camaras.php',
        'ayuda'   => 'Las cámaras por sucursal, con su grabador y acceso.',
    ],
    'redes' => [
        'titulo'  => 'Red',
        'icono'   => 'fa-network-wired',
        'archivo' => 'redes.php',
        'ayuda'   => 'Los firewall, switch y antenas de cada sucursal, con su IP, serie, firmware y cómo se entra.',
    ],
];

/* Pestaña que se abre al entrar: la de la URL si existe, si no la primera. */
$panelInv = trim((string)($_GET['panel'] ?? ''));
if (!isset($seccionesInv[$panelInv])) {
    $panelInv = (string)array_key_first($seccionesInv);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Inventario - Soporte IT</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="css/estilos.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root { --yellow:#ffc107; --line:#e5e7eb; }
        * { box-sizing: border-box; }
        html, body { height: 100%; }
        body {
            margin: 0;
            background: #f4f5f7;
            color: #111;
            font-family: Arial, Helvetica, sans-serif;
            overflow: hidden;
        }
        .main-content { height: 100vh; display: flex; flex-direction: column; min-height: 0; }

        /* La barra de pestañas: lo único que pone esta página. Todo lo demás lo
           dibuja la sección que está abierta. */
        .barra-inv {
            flex: 0 0 auto;
            background: #fff;
            border-bottom: 1px solid var(--line);
            padding: 10px 18px;
            display: flex;
            align-items: center;
            gap: 14px;
            flex-wrap: wrap;
        }
        .barra-inv h1 {
            margin: 0;
            font-size: 15px;
            font-weight: 900;
            text-transform: uppercase;
            color: #111;
            display: flex;
            align-items: center;
            gap: 9px;
            white-space: nowrap;
        }
        .barra-inv h1 i { color: var(--yellow); }

        .pestanas { display: flex; gap: 8px; flex-wrap: wrap; }
        .pestana {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            border: 1px solid var(--line);
            background: #fff;
            color: #475569;
            border-radius: 8px;
            padding: 9px 15px;
            font-size: 12px;
            font-weight: 900;
            text-transform: uppercase;
            letter-spacing: .3px;
            cursor: pointer;
            box-shadow: 0 3px 10px rgba(0,0,0,.04);
            transition: .15s ease;
        }
        .pestana i { color: #94a3b8; }
        .pestana:hover { border-color: var(--yellow); color: #111; }
        .pestana.activa { background: #111; color: var(--yellow); border-color: #111; }
        .pestana.activa i { color: var(--yellow); }

        .ayuda-inv {
            margin-left: auto;
            font-size: 11px;
            font-weight: 800;
            color: #64748b;
            max-width: 520px;
            line-height: 1.35;
            text-align: right;
        }

        /* Los marcos: solo el de la pestaña abierta se muestra. Los demás quedan
           cargados, así volver a una sección es instantáneo. */
        .marcos { flex: 1 1 auto; min-height: 0; position: relative; }
        .marco-inv {
            display: none;
            width: 100%;
            height: 100%;
            border: 0;
            background: #f4f5f7;
        }
        .marco-inv.abierto { display: block; }

        .cargando-inv {
            position: absolute;
            inset: 0;
            display: none;
            align-items: center;
            justify-content: center;
            gap: 10px;
            background: #f4f5f7;
            color: #64748b;
            font-size: 13px;
            font-weight: 900;
            text-transform: uppercase;
        }
        .cargando-inv.visible { display: flex; }

        @media (max-width: 900px) {
            .ayuda-inv { display: none; }
            .barra-inv { padding: 8px 12px; gap: 10px; }
        }
    </style>
</head>
<body>
<?php include 'sidebar.php'; ?>

<div class="main-content">
    <?php /* Sin barra de pestañas arriba: las secciones se eligen en el grupo
             "Maestro" del menú de la izquierda, así la pantalla queda entera para
             el listado. Cada enlace del menú entra con ?panel=. */ ?>
    <div class="marcos">
        <div class="cargando-inv visible" id="cargandoInv"><i class="fas fa-spinner fa-spin"></i> Cargando…</div>

        <iframe class="marco-inv abierto"
                id="marco-<?= h($panelInv) ?>"
                title="<?= h($seccionesInv[$panelInv]['titulo']) ?>"
                src="<?= h($seccionesInv[$panelInv]['archivo']) ?>"></iframe>
    </div>
</div>

<script>
    /* Solo se carga la sección que se pidió. El aviso de "cargando" se apaga
       cuando termina de aparecer. */
    (function(){
        const marco = document.querySelector('.marco-inv');
        const aviso = document.getElementById('cargandoInv');
        if (!marco || !aviso) return;
        marco.addEventListener('load', () => aviso.classList.remove('visible'), { once: true });
    })();
</script>
</body>
</html>
