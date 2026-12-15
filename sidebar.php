<?php 
$pagina_actual = basename($_SERVER['PHP_SELF'] ?? '');
$nombreSesion = trim((string)($_SESSION['nombre_usuario'] ?? 'Soporte IT'));
$rolSesion = trim((string)($_SESSION['rol'] ?? 'Control de Infraestructura'));

function sidebarActivo($archivo) {
    $actual = basename($_SERVER['PHP_SELF'] ?? '');
    return $actual === $archivo ? 'active' : '';
}
?>
<style>
    :root {
        --treck-yellow: #ffc107;
        --treck-black: #050505;
        --treck-dark: #171717;
        --treck-menu: #101010;
        --treck-text: #cbd5e1;
    }

    /*
       EL MENÚ SE VE IGUAL EN TODAS LAS PÁGINAS
       Antes tomaba prestada la letra y el box-sizing de cada página, así que en una
       salía con Segoe UI y en otra con Akhand, y los altos cambiaban por un par de
       píxeles. Ahora los fija él mismo y no depende de dónde se incluya.
       Ojo: la letra se pone solo en .sidebar (los hijos la heredan). No se toca la
       de los <i>, que traen la suya de Font Awesome; si se les cambia, los iconos
       dejan de dibujarse.
    */
    .sidebar,
    .sidebar *:not(i) { box-sizing: border-box; }

    .sidebar {
        width: 240px;
        min-width: 240px;
        height: 100vh;
        background: #000;
        color: #fff;
        position: fixed;
        left: 0;
        top: 0;
        overflow-y: auto;
        z-index: 1000;
        border-right: 1px solid #111;
        font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        font-size: 14px;
        line-height: normal;
        text-align: left;
        letter-spacing: normal;
        /* En columna y con el pie abajo: css/estilos.css trae una versión vieja del
           menú y las páginas que la cargan quedaban distintas de las que no. */
        display: flex;
        flex-direction: column;
    }

    .sidebar-header {
        flex: 0 0 auto;
        height: 88px;
        display: flex;
        align-items: center;
        justify-content: center;
        background: #000;
        color: var(--treck-yellow);
        font-size: 20px;
        font-weight: 900;
        letter-spacing: 1.5px;
        border-bottom: 2px solid var(--treck-yellow);
    }

    .user-card {
        margin: 16px 14px 20px;
        padding: 14px;
        background: var(--treck-dark);
        border-radius: 8px;
        display: flex;
        align-items: center;
        gap: 12px;
        border: 1px solid #333;
    }

    .user-card .avatar {
        width: 38px;
        height: 38px;
        background: var(--treck-yellow);
        color: #000;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        flex: 0 0 38px;
        font-size: 15px;
    }

    .user-card .user-name {
        font-size: 13px;
        font-weight: 400;   /* sin negrita: es el nombre de quien esta conectado, no un titulo */
        color: #fff;
        line-height: 1.15;
        max-width: 140px;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .user-card .user-role {
        font-size: 11px;
        color: #94a3b8;
        margin-top: 3px;
        line-height: 1.15;
        max-width: 140px;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .nav-menu {
        display: flex;
        flex-direction: column;
        padding: 0;
        margin: 0;
        /* Ocupa lo que sobra para que Cerrar sesión quede siempre abajo. */
        flex: 1 1 auto;
        min-height: 0;
        overflow-y: auto;
    }

    .nav-menu a {
        min-height: 48px;
        display: flex;
        align-items: center;
        gap: 14px;
        padding: 0 24px;
        margin: 0;
        color: #cbd5e1;
        text-decoration: none;
        font-size: 14px;
        font-weight: 700;
        border-left: 4px solid transparent;
        transition: .15s ease;
    }

    .nav-menu a i {
        width: 18px;
        /* Sin margen: la separación con el texto la da el gap del enlace. La hoja
           vieja le ponía 12px y en esas páginas el texto salía más a la derecha. */
        margin: 0;
        text-align: center;
        color: #b9d5f0;
    }

    .nav-menu a:hover {
        background: #111;
        color: #fff;
    }

    .nav-menu a.active {
        background: #1b1b1b;
        color: var(--treck-yellow);
        border-left-color: var(--treck-yellow);
        font-weight: 900;
    }

    .nav-menu a.active i {
        color: var(--treck-yellow);
    }

    .sidebar-footer {
        flex: 0 0 auto;
        margin: 20px 14px 16px;
        border-top: 1px solid #222;
        padding-top: 14px;
    }

    .logout-link {
        min-height: 40px;
        border-radius: 8px;
        background: #111;
        color: #fff !important;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        text-decoration: none;
        font-size: 12px;
        font-weight: 900;
        text-transform: uppercase;
        border: 1px solid #333;
    }

    .logout-link:hover {
        background: #dc3545;
        border-color: #dc3545;
    }

    .main-content,
    .main {
        margin-left: 240px;
    }

    /*
       Cuando la página se abre dentro de un marco —las secciones de
       inventario.php— el menú no se repite: ya está en la página de afuera.
       Se resuelve acá, en el menú mismo, y no página por página: así funciona
       igual si la sección se recarga sola después de guardar.
       <a href="remotos.php" class="<?= sidebarActivo('remotos.php') ?>"><i class="fas fa-laptop-code"></i> Remotos</a>
       <a href="chips.php" class="<?= sidebarActivo('chips.php') ?>"><i class="fas fa-sim-card"></i> Chips</a>
       <a href="camaras.php" class="<?= sidebarActivo('camaras.php') ?>"><i class="fas fa-video"></i> Camaras</a>
       <a href="impresoras.php" class="<?= sidebarActivo('impresoras.php') ?>"><i class="fas fa-print"></i> Impresoras</a>
       <a href="contratos.php" class="<?= sidebarActivo('contratos.php') ?>"><i class="fas fa-file-contract"></i> Contratos / Accesos</a>
        <?php /* Entra directo al historial mensual, que es donde se cargan los
                 contadores. Antes había que pasar por el botón "Historial" de la
                 pantalla de impresoras. */ ?>
        <a href="registro_nuevo_usuarios.php" class="<?= sidebarActivo('registro_nuevo_usuarios.php') ?>"><i class="fas fa-project-diagram"></i> Registro de Datos</a>
       
    */
    html.dentro-de-marco .sidebar { display: none !important; }
    html.dentro-de-marco .main-content,
    html.dentro-de-marco .main { margin-left: 0 !important; }

    /*
       GRUPO DESPLEGABLE "MAESTRO"
       Se aprieta el título y se abren las secciones que antes eran botones
       arriba de la página. Cada una entra a su pestaña de Inventario.
    */
    .nav-grupo {
        width: 100%;
        min-height: 48px;
        display: flex;
        align-items: center;
        gap: 14px;
        padding: 0 24px;
        background: none;
        border: 0;
        border-left: 4px solid transparent;
        color: #cbd5e1;
        font-family: inherit;
        font-size: 14px;
        font-weight: 700;
        text-align: left;
        cursor: pointer;
        transition: .15s ease;
    }
    .nav-grupo i.icono { width: 18px; text-align: center; color: #b9d5f0; }
    .nav-grupo .flecha { margin-left: auto; font-size: 11px; color: #8b98a8; transition: transform .15s ease; }
    .nav-grupo:hover { background: #111; color: #fff; }
    .nav-grupo.abierto { color: var(--treck-yellow); border-left-color: var(--treck-yellow); background: #1b1b1b; }
    .nav-grupo.abierto i.icono, .nav-grupo.abierto .flecha { color: var(--treck-yellow); }
    .nav-grupo.abierto .flecha { transform: rotate(180deg); }

    .nav-sub { display: none; background: #0b0b0b; padding: 4px 0 8px; }
    .nav-sub.abierto { display: block; }
    .nav-sub a {
        min-height: 38px;
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 0 24px 0 46px;
        color: #b6c2d1;
        text-decoration: none;
        font-size: 13px;
        font-weight: 700;
        border-left: 4px solid transparent;
    }
    .nav-sub a:hover { background: #151515; color: #fff; }
    .nav-sub a.active {
        color: var(--treck-yellow);
        border-left-color: var(--treck-yellow);
        background: #1b1b1b;
        font-weight: 900;
    }
    .nav-sub a i { width: 15px; text-align: center; font-size: 12px; color: #7f8b9a; }
    .nav-sub a.active i { color: var(--treck-yellow); }
</style>

<script>
    /* Se marca antes de dibujar el menú para que no alcance a aparecer. */
    if (window.self !== window.top) document.documentElement.classList.add('dentro-de-marco');
</script>

<aside class="sidebar">
    <div class="sidebar-header"></div>

    <div class="user-card">
        <div class="avatar"><i class="fas fa-user-tie"></i></div>
        <div>
            <div class="user-name"><?= htmlspecialchars($nombreSesion, ENT_QUOTES, 'UTF-8') ?></div>
            <div class="user-role"><?= htmlspecialchars($rolSesion, ENT_QUOTES, 'UTF-8') ?></div>
        </div>
    </div>

    <nav class="nav-menu">
        <a href="index.php" class="<?= sidebarActivo('index.php') ?>"><i class="fas fa-home"></i> Inicio</a>
        <?php
            /* Grupo "Maestro": se aprieta el título y se abren las seis secciones.
               Cada una entra a su pestaña de Inventario, así no hacen falta botones
               arriba de la página. Para sumar una sección se agrega acá nomás. */
            $seccionesMaestro = [
                'usuarios'   => ['Usuarios', 'fa-users'],
                'equipos'    => ['Equipos / PC', 'fa-desktop'],
                'impresoras' => ['Impresoras', 'fa-print'],
                'remotos'    => ['Remotos', 'fa-laptop-code'],
                'anexos'     => ['Anexos', 'fa-phone'],
                'chips'      => ['Chips', 'fa-sim-card'],
                'camaras'    => ['Cámaras', 'fa-video'],
                'redes'      => ['Red', 'fa-network-wired'],
            ];
            $panelActual = trim((string)($_GET['panel'] ?? ''));
            $enInventario = basename($_SERVER['PHP_SELF'] ?? '') === 'inventario.php';
            if ($enInventario && !isset($seccionesMaestro[$panelActual])) {
                $panelActual = 'usuarios';   // la que abre por defecto
            }
        ?>
        <button type="button" class="nav-grupo <?= $enInventario ? 'abierto' : '' ?>" id="grupoMaestro" onclick="alternarGrupoMaestro()" aria-expanded="<?= $enInventario ? 'true' : 'false' ?>">
            <i class="fas fa-boxes-stacked icono"></i> Maestros
            <i class="fas fa-chevron-down flecha"></i>
        </button>
        <div class="nav-sub <?= $enInventario ? 'abierto' : '' ?>" id="subMaestro">
            <?php foreach ($seccionesMaestro as $claveSec => $infoSec): ?>
                <a href="inventario.php?panel=<?= urlencode($claveSec) ?>"
                   class="<?= ($enInventario && $panelActual === $claveSec) ? 'active' : '' ?>">
                    <i class="fas <?= $infoSec[1] ?>"></i> <?= $infoSec[0] ?>
                </a>
            <?php endforeach; ?>
        </div>

        <a href="sucursales_infra.php" class="<?= sidebarActivo('sucursales_infra.php') ?>"><i class="fas fa-building"></i> Sucursales</a>
        <a href="firmas.php" class="<?= sidebarActivo('firmas.php') ?>"><i class="fas fa-signature"></i> Firmas Treck</a>
        <a href="ver_contadores.php" class="<?= sidebarActivo('ver_contadores.php') ?>"><i class="fas fa-calendar-alt"></i> Cargar contadores</a>
        <a href="gestion_compras.php" class="<?= sidebarActivo('gestion_compras.php') ?>"><i class="fas fa-clipboard-list"></i> Gestión de compras</a>
        <a href="papelera.php" class="<?= sidebarActivo('papelera.php') ?>"><i class="fas fa-trash-can"></i> Papelera</a>
        <a href="compras.php" class="<?= sidebarActivo('compras.php') ?>"><i class="fas fa-cart-shopping"></i> Control de Facturas/Compras</a>
    </nav>

    <div class="sidebar-footer">
        <a href="logout.php" class="logout-link"><i class="fas fa-right-from-bracket"></i> Cerrar sesión</a>
    </div>
</aside>

<script>
    /*
       Abre y cierra el grupo "Maestro". No se recuerda de una página a otra a
       propósito: queda abierto solo mientras estás dentro de una de sus secciones
       (Inventario). Si te vas a Inicio o a otra parte, se cierra solo.
    */
    function alternarGrupoMaestro() {
        const boton = document.getElementById('grupoMaestro');
        const lista = document.getElementById('subMaestro');
        if (!boton || !lista) return;
        const abierto = !lista.classList.contains('abierto');
        lista.classList.toggle('abierto', abierto);
        boton.classList.toggle('abierto', abierto);
        boton.setAttribute('aria-expanded', abierto ? 'true' : 'false');
    }

    /* Por si quedó guardado de antes, cuando el grupo se recordaba. */
    try { localStorage.removeItem('maestroAbierto'); } catch (e) {}
</script>
