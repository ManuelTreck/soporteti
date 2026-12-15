<?php
/* USUARIOS_LISTADO_REPORTES_2026_06_03: usuarios.php queda como listado/reportes; edición completa se hace desde mapa.php. */
require 'conexion.php';
require 'auth.php';
require 'remoto_lib.php';   /* la clave del remoto es de la cuenta, no de la persona */
require 'anexos_estado.php';   /* la regla de ocupado/disponible de los anexos, una sola para todos */
require 'bloqueo_usuario.php';  /* qué se libera cuando se bloquea a una persona */

$puedeEditarUsuarios = function_exists('esAdmin') ? esAdmin() : false;

/*
   Áreas y cargos del maestro: las mismas listas que usa la ficha del mapa
   relacional (mapa.php), para que el sistema no ofrezca dos vocabularios
   distintos para lo mismo.

   Si un usuario tiene guardada un área o un cargo que no está en la lista, el
   maestro la agrega como opción al cargarlo: nunca se pierde lo que ya está.
*/
$areas_opciones = [
    'Administracion', 'Cobranza', 'Comex', 'Compras', 'Contabilidad', 'Diseño', 'ECommerce',
    'Externo', 'Facturacion', 'Fall Protection', 'General', 'Informatica', 'Logística',
    'Marketing', 'Planificación', 'Recursos Humanos', 'Servicio Tecnico', 'Taller Corporativo',
    'Ventas'
];

$cargos_opciones = [
    'Administrativo', 'Asistente', 'Bodega', 'Externo', 'Gerente', 'Grupo', 'Jefe Bodega',
    'Jefe Sucursal', 'Logística', 'Vendedor'
];

$sucursales_opciones = [
    'Arica',
    'Iquique',
    'Antofagasta',
    'Calama',
    'Copiapo',
    'La Serena',
    'Salamanca',
    'Los Andes',
    'Viña del Mar',
    'Casa Matriz',
    'Sala de Ventas',
    'Quilicura',
    'Valle Grande',
    'Rancagua',
    'Talca',
    'Concepcion',
    'Los Angeles',
    'Temuco',
    'Puerto Montt',
    'Punta Arenas',
    'Peru',
    'Uruguay',
    'Externo',
    'Grupo'
];

/*
    usuarios.php
    Vista de listado y reportes. La edición completa se realiza desde mapa.php:
    - Formulario compacto a la izquierda
    - Listado general a la derecha
    - Buscador largo
    - Filtros por columna
    - Click en fila carga el usuario al CRUD
    - Confirmación antes de guardar y eliminar

    Llave de edición: RUT.
*/

function h($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function normalizarRut($rut) {
    $rut = trim((string)$rut);
    $rut = str_replace(['.', ' '], '', $rut);
    return $rut;
}

function generarRutProvisorio(PDO $pdo) {
    /*
        Permite crear usuarios sin RUT real.
        Se genera un RUT interno alto para no chocar con RUT reales.
        Queda guardado en usuarios.rut y usuarios.dv.
    */
    $base = 990000000;

    for ($i = 0; $i < 300; $i++) {
        $rut = (string)($base + random_int(1000, 999999));
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM usuarios WHERE rut = ?");
        $stmt->execute([$rut]);

        if ((int)$stmt->fetchColumn() === 0) {
            return [$rut, '0'];
        }
    }

    return [(string)($base + time()), '0'];
}

function fechaInput($fecha) {
    $fecha = trim((string)$fecha);
    if ($fecha === '' || strtoupper($fecha) === 'NULL' || $fecha === '0000-00-00') return '';
    $ts = strtotime($fecha);
    return $ts ? date('Y-m-d', $ts) : '';
}

function valorPost($campo) {
    return trim((string)($_POST[$campo] ?? ''));
}

function normalizarMac($mac) {
    $mac = strtoupper(trim((string)$mac));
    $mac = preg_replace('/[^A-F0-9]/', '', $mac);
    if (strlen($mac) !== 12) return '';
    return implode('-', str_split($mac, 2));
}

function macKey($mac) {
    return strtoupper(preg_replace('/[^A-F0-9]/', '', (string)$mac));
}

function normalizarNombreCruceUsuarios($nombre) {
    $nombre = mb_strtolower(trim((string)$nombre), 'UTF-8');
    $nombre = str_replace(
        ['á','é','í','ó','ú','ñ','ü'],
        ['a','e','i','o','u','n','u'],
        $nombre
    );
    $nombre = preg_replace('/[^a-z0-9 ]+/u', ' ', $nombre);
    $nombre = preg_replace('/\s+/', ' ', $nombre);
    return trim($nombre);
}

function normalizarSucursalUsuario($sucursal) {
    $original = trim((string)($sucursal ?? ''));
    if ($original === '' || strtoupper($original) === 'NULL') return '';

    $key = normalizarNombreCruceUsuarios($original);

    $map = [
        'santa rosa' => 'Casa Matriz',
        'santiago' => 'Casa Matriz',
        'casa matriz' => 'Casa Matriz',
        'sala ventas' => 'Sala de Ventas',
        'sala de ventas' => 'Sala de Ventas',
        'cd valle grande' => 'Valle Grande',
        'cd vallegrande' => 'Valle Grande',
        'centro distribucion' => 'Valle Grande',
        'centro de distribucion' => 'Valle Grande',
        'centro distribucion valle grande' => 'Valle Grande',
        'valle grande' => 'Valle Grande',
        'vina del mar' => 'Viña del Mar',
        'viña del mar' => 'Viña del Mar',
        'concepcion' => 'Concepcion',
        'concepcion ' => 'Concepcion',
        'copiapo' => 'Copiapo',
        'iquique' => 'Iquique',
        'antofagasta' => 'Antofagasta',
        'calama' => 'Calama',
        'la serena' => 'La Serena',
        'salamanca' => 'Salamanca',
        'los andes' => 'Los Andes',
        'quilicura' => 'Quilicura',
        'rancagua' => 'Rancagua',
        'talca' => 'Talca',
        'los angeles' => 'Los Angeles',
        'temuco' => 'Temuco',
        'puerto montt' => 'Puerto Montt',
        'punta arenas' => 'Punta Arenas',
        'peru' => 'Peru',
        'perú' => 'Peru',
        'uruguay' => 'Uruguay',
        'externo' => 'Externo',
        'grupo' => 'Grupo'
    ];

    return $map[$key] ?? $original;
}


/* Campos reales vistos en la tabla usuarios */
$campos_usuario = [
    'rut',
    'dv',
    'nombre',
    'area',
    'cargo',
    'sucursal',
    'sexo',
    'bloqueado',
    'f_desvinculado',
    'fecha_ingreso',
    'correo',
    'pass_correo',
    'celular',
    'anexo',
    'modelo_telefono_fijo',
    'numero_fijo',
    'fecha_entrega_celular',
    'modelo_celular',
    'mac_asig',
    'windows',
    'procesador',
    'memoria',
    'nombre_equipo',
    'tipo_equipo',
    'impresora_asig',
    'monitor',
    'tarjeta_wifi',
    'usuario_remoto',
    'servidor',
    'compartido',
    'clave_remoto',
    'usuario_sap',
    'licencia_sap',
    /* Estos cuatro existían en la tabla y se editaban solo desde el mapa
       relacional. Se agregan para que la ficha del usuario también los guarde.
       Ojo: al estar en esta lista, todo formulario que guarde un usuario tiene
       que mandarlos (el maestro los lleva en su bloque escondido), porque el
       UPDATE escribe siempre las columnas de esta lista. */
    'mac_celular',
    'clave_sap',
    'cotizador',
    'clave_cotizador'
];


/* =========================================================
   EXPORTAR EXCEL: USUARIOS ACTIVOS O BLOQUEADOS
   Descarga todos los usuarios que se muestran en la página.
   No toma en cuenta fecha de desvinculación; solo bloqueado.

   Es una sola exportación para las dos vistas: lo único que cambia es a
   quién trae, el nombre del archivo y el título de adentro. Las columnas
   son las mismas, así que las dos planillas se pueden comparar entre sí.
   ========================================================= */
if (isset($_GET['exportar_activos_excel']) || isset($_GET['exportar_bloqueados_excel'])) {
    $soloBloqueados = isset($_GET['exportar_bloqueados_excel']);
    $filename = ($soloBloqueados ? 'usuarios_bloqueados_' : 'usuarios_activos_') . date('Y-m-d_H-i') . '.xls';

    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    /* La misma condición que usan los contadores de arriba de la pantalla,
       para que el Excel traiga exactamente las personas que se ven en la
       lista y los dos números calcen. */
    $condicionExport = $soloBloqueados
        ? "LOWER(TRIM(bloqueado)) IN ('si', 'sí', '1', 'bloqueado')"
        : "(bloqueado IS NULL
                OR TRIM(bloqueado) = ''
                OR LOWER(TRIM(bloqueado)) IN ('no', '0', 'activo'))";

    $stmtExport = $pdo->query("
        SELECT *
        FROM usuarios
        WHERE
            nombre IS NOT NULL
            AND TRIM(nombre) <> ''
            AND " . $condicionExport . "
        ORDER BY nombre ASC
    ");
    $rowsExport = $stmtExport->fetchAll(PDO::FETCH_ASSOC);

    $columnasExcel = [
        'RUT completo' => function($r) {
            $rut = trim((string)($r['rut'] ?? ''));
            $dv = trim((string)($r['dv'] ?? ''));
            return $rut . ($dv !== '' ? '-' . $dv : '');
        },
        'Nombre' => 'nombre',
        'Área' => 'area',
        'Cargo' => 'cargo',
        'Sucursal' => function($r) { return normalizarSucursalUsuario($r['sucursal'] ?? ''); },
        'Bloqueado' => 'bloqueado',
        'Correo' => 'correo',
        'Pass correo' => 'pass_correo',
        'Celular' => 'celular',
        'Anexo' => 'anexo',
        'Modelo teléfono fijo' => 'modelo_telefono_fijo',
        'Número fijo' => 'numero_fijo',
        'Fecha entrega celular' => 'fecha_entrega_celular',
        'Modelo celular' => 'modelo_celular',
        'MAC asignada' => 'mac_asig',
        'Nombre equipo' => 'nombre_equipo',
        'Windows' => 'windows',
        'Procesador' => 'procesador',
        'Memoria' => 'memoria',
        'Tipo equipo' => 'tipo_equipo',
        'Impresora asignada' => 'impresora_asig',
        'Monitor' => 'monitor',
        'Tarjeta WiFi' => 'tarjeta_wifi',
        'Usuario remoto' => 'usuario_remoto',
        'Servidor' => 'servidor',
        'Compartido' => 'compartido',
        'Clave remoto' => 'clave_remoto',
        'Usuario SAP' => 'usuario_sap',
        'Licencia SAP' => 'licencia_sap'
    ];

    echo "\xEF\xBB\xBF";
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8">';
    echo '<style>
        table{border-collapse:collapse;font-family:Arial,Helvetica,sans-serif;font-size:12px;}
        th{background:#111;color:#ffc107;font-weight:900;text-transform:uppercase;border:1px solid #555;padding:7px;}
        td{border:1px solid #ccc;padding:6px;mso-number-format:"\\@";}
        .title{font-size:18px;font-weight:900;margin-bottom:6px;}
        .meta{font-size:12px;margin-bottom:12px;color:#444;}
    

/* =========================================================
   FIX SCROLL FINAL LISTADO USUARIOS
   Evita que la última fila quede cortada al llegar al final.
   ========================================================= */
.main-content {
    height: 100vh !important;
    min-height: 0 !important;
    overflow: hidden !important;
}

.page {
    height: calc(100vh - 72px) !important;
    min-height: 0 !important;
    overflow: hidden !important;
    padding-bottom: 26px !important;
}

.right-column {
    min-height: 0 !important;
    height: 100% !important;
    overflow: hidden !important;
}

.user-list-box {
    height: 100% !important;
    min-height: 0 !important;
    display: flex !important;
    flex-direction: column !important;
    overflow: hidden !important;
}

.user-list-box .list-header,
.user-list-box .report-kpis,
.user-list-box .filters-top {
    flex: 0 0 auto !important;
}

.table-scroll {
    flex: 1 1 auto !important;
    min-height: 0 !important;
    height: auto !important;
    max-height: none !important;
    overflow-y: auto !important;
    overflow-x: hidden !important;
    padding-right: 8px !important;
    padding-bottom: 70px !important;
    scrollbar-gutter: stable !important;
}

#usuariosTable {
    margin-bottom: 35px !important;
}


/* =========================================================
   USUARIOS: BLOQUEAR DIRECTO DESDE LISTADO
   ========================================================= */
#usuariosTable .small-btn.block {
    background: #dc3545 !important;
    border-color: #dc3545 !important;
    color: #fff !important;
    min-width: 82px !important;
}

body.modo-activos #usuariosTable .action-stack {
    display: flex !important;
    flex-direction: row !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 6px !important;
}

body.modo-activos #usuariosTable .small-btn.edit {
    min-width: 62px !important;
}


/* =========================================================
   USUARIOS: BOTÓN BLOQUEAR EN LISTADO
   ========================================================= */
#usuariosTable .td-accion .action-stack{
    display:flex !important;
    flex-direction:row !important;
    align-items:center !important;
    justify-content:center !important;
    gap:6px !important;
}

#usuariosTable .small-btn.block{
    background:#dc3545 !important;
    border-color:#dc3545 !important;
    color:#fff !important;
    min-width:78px !important;
}

#usuariosTable .small-btn.edit{
    min-width:62px !important;
}


/* =========================================================
   USUARIOS: ACCIONES SUPERIORES MÁS LIMPIAS
   ========================================================= */
.top-actions{
    gap:8px !important;
}

.top-pill{
    height:34px !important;
    padding:0 13px !important;
    border-radius:10px !important;
    font-size:11px !important;
    box-shadow:none !important;
    border:2px solid transparent !important;
}

.top-pill.black{
    background:#111 !important;
    color:#ffc107 !important;
    border-color:#111 !important;
}

.top-pill.red{
    background:#fff !important;
    color:#dc3545 !important;
    border-color:#dc3545 !important;
}

.top-pill.green{
    background:#fff !important;
    color:#28a745 !important;
    border-color:#28a745 !important;
}

.top-pill.yellow{
    background:#ffc107 !important;
    color:#111 !important;
    border-color:#ffc107 !important;
}

.top-pill.active-filter{
    background:#111 !important;
    color:#ffc107 !important;
    border-color:#ffc107 !important;
    box-shadow:0 0 0 3px rgba(255,193,7,.22) !important;
}

/* Modal bloqueo */
#modalBloquear .modal-box{
    border-top-color:#dc3545 !important;
}

#modalBloquear .modal-icon-danger{
    width:54px;
    height:54px;
    border-radius:50%;
    background:#fdecef;
    color:#dc3545;
    display:flex;
    align-items:center;
    justify-content:center;
    margin:0 auto 12px;
    font-size:22px;
}

#modalBloquear .modal-warning-text{
    font-size:13px;
    color:#555;
    font-weight:800;
    line-height:1.35;
}

#modalBloquear .modal-info{
    text-align:left;
}

#modalBloquear .modal-delete{
    background:#dc3545 !important;
    color:#fff !important;
}


/* =========================================================
   USUARIOS: TOPBAR ORDENADO
   ========================================================= */
.usuarios-topbar{
    height:72px !important;
    padding:0 28px !important;
    gap:18px !important;
}

.topbar-title-block h1{
    font-size:20px !important;
    margin:0 !important;
    font-weight:900 !important;
}

.topbar-title-block p{
    font-size:12px !important;
    margin:4px 0 0 !important;
    color:#555 !important;
    font-weight:700 !important;
}

.usuarios-toolbar{
    margin-left:auto !important;
    display:flex !important;
    align-items:center !important;
    justify-content:flex-end !important;
    gap:12px !important;
    min-width:0 !important;
}

.toolbar-group{
    height:42px !important;
    display:flex !important;
    align-items:center !important;
    gap:6px !important;
    background:#f7f7f7 !important;
    border:1px solid #e2e2e2 !important;
    border-radius:999px !important;
    padding:4px !important;
}

.toolbar-label{
    padding:0 7px 0 10px !important;
    color:#777 !important;
    font-size:10px !important;
    font-weight:900 !important;
    text-transform:uppercase !important;
    letter-spacing:.3px !important;
}

.toolbar-btn{
    height:32px !important;
    padding:0 11px !important;
    border-radius:999px !important;
    border:0 !important;
    background:#fff !important;
    color:#111 !important;
    display:inline-flex !important;
    align-items:center !important;
    justify-content:center !important;
    gap:7px !important;
    text-decoration:none !important;
    font-size:11px !important;
    font-weight:900 !important;
    text-transform:uppercase !important;
    line-height:1 !important;
    white-space:nowrap !important;
    box-shadow:none !important;
}

.toolbar-btn i{ color:#ffc107 !important; }

.toolbar-btn b{
    min-width:22px !important;
    height:22px !important;
    padding:0 7px !important;
    border-radius:999px !important;
    background:#111 !important;
    color:#ffc107 !important;
    display:inline-flex !important;
    align-items:center !important;
    justify-content:center !important;
    font-size:11px !important;
}

.toolbar-btn.active{
    background:#111 !important;
    color:#ffc107 !important;
}

.toolbar-btn.danger i{ color:#dc3545 !important; }

.toolbar-btn.danger.active{
    background:#dc3545 !important;
    color:#fff !important;
}

.toolbar-btn.danger.active i{ color:#fff !important; }

.toolbar-btn.danger.active b{
    background:#fff !important;
    color:#dc3545 !important;
}

.toolbar-btn.export i{ color:#28a745 !important; }

.toolbar-btn:hover{
    transform:translateY(-1px) !important;
    filter:brightness(.98) !important;
}

@media (max-width: 1180px){
    .usuarios-topbar{
        height:auto !important;
        min-height:72px !important;
        align-items:flex-start !important;
        flex-direction:column !important;
        padding:14px 18px !important;
    }
    .usuarios-toolbar{
        width:100% !important;
        justify-content:flex-start !important;
        flex-wrap:wrap !important;
    }
}

@media (max-width: 720px){
    .toolbar-group{
        width:100% !important;
        justify-content:flex-start !important;
        overflow-x:auto !important;
    }
}


/* =========================================================
   FIX TOPBAR USUARIOS - DISEÑO CORRECTO
   ========================================================= */
.usuarios-topbar{
    height:72px !important;
    padding:0 28px !important;
    gap:18px !important;
    background:#fff !important;
    border-bottom:1px solid #ddd !important;
    display:flex !important;
    align-items:center !important;
    justify-content:space-between !important;
}

.topbar-title-block h1{
    font-size:20px !important;
    margin:0 !important;
    font-weight:900 !important;
    color:#111 !important;
}

.topbar-title-block p{
    font-size:12px !important;
    margin:4px 0 0 !important;
    color:#555 !important;
    font-weight:700 !important;
}

.usuarios-toolbar{
    margin-left:auto !important;
    display:flex !important;
    align-items:center !important;
    justify-content:flex-end !important;
    gap:12px !important;
    min-width:0 !important;
}

.toolbar-group{
    height:42px !important;
    display:flex !important;
    align-items:center !important;
    gap:6px !important;
    background:#f7f7f7 !important;
    border:1px solid #e2e2e2 !important;
    border-radius:999px !important;
    padding:4px !important;
}

.toolbar-label{
    padding:0 7px 0 10px !important;
    color:#777 !important;
    font-size:10px !important;
    font-weight:900 !important;
    text-transform:uppercase !important;
    letter-spacing:.3px !important;
}

.toolbar-btn{
    height:32px !important;
    min-width:auto !important;
    padding:0 11px !important;
    border-radius:999px !important;
    border:0 !important;
    background:#fff !important;
    color:#111 !important;
    display:inline-flex !important;
    align-items:center !important;
    justify-content:center !important;
    gap:7px !important;
    text-decoration:none !important;
    font-size:11px !important;
    font-weight:900 !important;
    text-transform:uppercase !important;
    line-height:1 !important;
    white-space:nowrap !important;
    box-shadow:none !important;
}

.toolbar-btn i{
    color:#ffc107 !important;
    font-size:12px !important;
}

.toolbar-btn b{
    min-width:22px !important;
    height:22px !important;
    padding:0 7px !important;
    border-radius:999px !important;
    background:#111 !important;
    color:#ffc107 !important;
    display:inline-flex !important;
    align-items:center !important;
    justify-content:center !important;
    font-size:11px !important;
}

.toolbar-btn.active{
    background:#111 !important;
    color:#ffc107 !important;
}

.toolbar-btn.active i{
    color:#ffc107 !important;
}

.toolbar-btn.danger i{
    color:#dc3545 !important;
}

.toolbar-btn.danger.active{
    background:#dc3545 !important;
    color:#fff !important;
}

.toolbar-btn.danger.active i{
    color:#fff !important;
}

.toolbar-btn.danger.active b{
    background:#fff !important;
    color:#dc3545 !important;
}

.toolbar-btn.export i{
    color:#28a745 !important;
}

.toolbar-btn:hover{
    transform:translateY(-1px) !important;
    filter:brightness(.98) !important;
}

@media (max-width:1180px){
    .usuarios-topbar{
        height:auto !important;
        min-height:72px !important;
        align-items:flex-start !important;
        flex-direction:column !important;
        padding:14px 18px !important;
    }

    .usuarios-toolbar{
        width:100% !important;
        justify-content:flex-start !important;
        flex-wrap:wrap !important;
        margin-left:0 !important;
    }
}

@media (max-width:720px){
    .toolbar-group{
        width:100% !important;
        justify-content:flex-start !important;
        overflow-x:auto !important;
    }
}


/* =========================================================
   TOPBAR USUARIOS FINAL
   ========================================================= */
.usuarios-topbar{
    height:72px !important;
    padding:0 28px !important;
    background:#fff !important;
    border-bottom:1px solid #ddd !important;
    display:flex !important;
    align-items:center !important;
    justify-content:space-between !important;
    gap:18px !important;
    flex:0 0 auto !important;
}

.usuarios-topbar h1{
    margin:0 !important;
    font-size:20px !important;
    font-weight:900 !important;
    color:#111 !important;
}

.usuarios-topbar p{
    margin:4px 0 0 !important;
    font-size:12px !important;
    color:#555 !important;
    font-weight:700 !important;
}

.usuarios-actions{
    margin-left:auto !important;
    display:flex !important;
    align-items:center !important;
    justify-content:flex-end !important;
    gap:12px !important;
}

.action-group{
    height:42px !important;
    display:flex !important;
    align-items:center !important;
    gap:6px !important;
    padding:4px !important;
    border:1px solid #e5e7eb !important;
    border-radius:999px !important;
    background:#f8f9fa !important;
}

.action-label{
    padding:0 7px 0 10px !important;
    font-size:10px !important;
    font-weight:900 !important;
    text-transform:uppercase !important;
    color:#777 !important;
    letter-spacing:.3px !important;
}

.action-btn{
    height:32px !important;
    padding:0 11px !important;
    border-radius:999px !important;
    border:1px solid #d7d7d7 !important;
    background:#fff !important;
    color:#111 !important;
    display:inline-flex !important;
    align-items:center !important;
    justify-content:center !important;
    gap:7px !important;
    text-decoration:none !important;
    font-size:11px !important;
    font-weight:900 !important;
    text-transform:uppercase !important;
    line-height:1 !important;
    white-space:nowrap !important;
    box-shadow:none !important;
}

.action-btn i{
    font-size:12px !important;
}

.action-btn b{
    min-width:22px !important;
    height:22px !important;
    padding:0 7px !important;
    border-radius:999px !important;
    background:#111 !important;
    color:#ffc107 !important;
    display:inline-flex !important;
    align-items:center !important;
    justify-content:center !important;
    font-size:11px !important;
}

.action-active i{
    color:#ffc107 !important;
}

.action-active.is-active{
    background:#111 !important;
    color:#ffc107 !important;
    border-color:#ffc107 !important;
}

.action-active.is-active b{
    background:#ffc107 !important;
    color:#111 !important;
}

.action-blocked{
    color:#dc3545 !important;
    border-color:#f0b6bf !important;
}

.action-blocked i{
    color:#dc3545 !important;
}

.action-blocked.is-active{
    background:#dc3545 !important;
    color:#fff !important;
    border-color:#dc3545 !important;
}

.action-blocked.is-active i{
    color:#fff !important;
}

.action-blocked.is-active b{
    background:#fff !important;
    color:#dc3545 !important;
}

.action-excel{
    color:#198754 !important;
    border-color:#b7e0c2 !important;
}

.action-excel i{
    color:#198754 !important;
}

.action-btn:hover{
    transform:translateY(-1px) !important;
    filter:brightness(.98) !important;
}

@media (max-width:1180px){
    .usuarios-topbar{
        height:auto !important;
        min-height:72px !important;
        flex-direction:column !important;
        align-items:flex-start !important;
        padding:14px 18px !important;
    }

    .usuarios-actions{
        width:100% !important;
        margin-left:0 !important;
        flex-wrap:wrap !important;
        justify-content:flex-start !important;
    }
}


/* TOPBAR USUARIOS INLINE FIX */
@media (max-width:1180px){
    .usuarios-topbar{
        height:auto !important;
        min-height:72px !important;
        flex-direction:column !important;
        align-items:flex-start !important;
        padding:14px 18px !important;
    }
    .usuarios-actions{
        margin-left:0 !important;
        width:100% !important;
        flex-wrap:wrap !important;
        justify-content:flex-start !important;
    }
}

</style></head><body class="modo-<?= h($modo_listado) ?>">';
    echo '<div class="title">' . ($soloBloqueados ? 'Usuarios bloqueados' : 'Usuarios activos / no bloqueados') . '</div>';
    echo '<div class="meta">Exportado: ' . h(date('d-m-Y H:i')) . ' · Total: ' . count($rowsExport) . '</div>';
    echo '<table><thead><tr>';

    foreach (array_keys($columnasExcel) as $titulo) {
        echo '<th>' . h($titulo) . '</th>';
    }

    echo '</tr></thead><tbody>';

    foreach ($rowsExport as $row) {
        echo '<tr>';
        foreach ($columnasExcel as $def) {
            if (is_callable($def)) {
                $valor = $def($row);
            } else {
                $valor = $row[$def] ?? '';
            }
            echo '<td>' . h($valor) . '</td>';
        }
        echo '</tr>';
    }

    echo '</tbody></table></body></html>';
    exit;
}


/* =========================================================
   EXPORTAR EXCEL: USUARIOS ACTIVOS SIN PC
   Ordenado por tabla sucursales. No modifica datos.
   ========================================================= */
function mapaOrdenSucursalesReporte(PDO $pdo) {
    $map = [];

    try {
        $stmtSuc = $pdo->query("SELECT zona, nombre, orden FROM sucursales ORDER BY orden ASC");
        while ($s = $stmtSuc->fetch(PDO::FETCH_ASSOC)) {
            $nombre = normalizarSucursalUsuario($s['nombre'] ?? '');
            $key = normalizarNombreCruceUsuarios($nombre);
            if ($key === '') continue;

            $info = [
                'zona' => trim((string)($s['zona'] ?? '')),
                'nombre' => $nombre,
                'orden' => (int)($s['orden'] ?? 9999)
            ];

            $map[$key] = $info;

            // Alias usados en el sistema para que Casa Matriz / Santiago y CD Valle Grande / Valle Grande queden en el mismo orden.
            if ($key === 'santiago') $map['casa matriz'] = $info;
            if ($key === 'casa matriz') $map['santiago'] = $info;
            if ($key === 'valle grande') $map['cd valle grande'] = $info;
            if ($key === 'cd valle grande') $map['valle grande'] = $info;
            if ($key === 'sala de ventas') $map['sala ventas'] = $info;
            if ($key === 'sala ventas') $map['sala de ventas'] = $info;
        }
    } catch (Throwable $e) {
        $map = [];
    }

    if (!$map) {
        $fallback = [
            ['Zona Norte','Arica'], ['Zona Norte','Iquique'], ['Zona Norte','Antofagasta'],
            ['Zona Norte','Calama'], ['Zona Norte','Copiapo'], ['Zona Norte','La Serena'],
            ['Zona Norte','Salamanca'], ['Zona Central','Los Andes'], ['Zona Central','Viña del Mar'],
            ['Zona Central','Santiago'], ['Zona Central','Sala de Ventas'], ['Zona Central','Quilicura'],
            ['Zona Central','Valle Grande'], ['Zona Central','Rancagua'], ['Zona Sur','Talca'],
            ['Zona Sur','Concepcion'], ['Zona Sur','Los Angeles'], ['Zona Sur','Temuco'],
            ['Zona Sur','Puerto Montt'], ['Zona Sur','Punta Arenas']
        ];

        foreach ($fallback as $i => $row) {
            [$zona, $nombre] = $row;
            $info = ['zona' => $zona, 'nombre' => $nombre, 'orden' => $i + 1];
            $key = normalizarNombreCruceUsuarios($nombre);
            $map[$key] = $info;
            if ($key === 'santiago') $map['casa matriz'] = $info;
            if ($key === 'valle grande') $map['cd valle grande'] = $info;
            if ($key === 'sala de ventas') $map['sala ventas'] = $info;
        }
    }

    return $map;
}

function infoSucursalReporte(array $map, $sucursal) {
    $sucursalNorm = normalizarSucursalUsuario($sucursal);
    $key = normalizarNombreCruceUsuarios($sucursalNorm);

    if ($key !== '' && isset($map[$key])) {
        return $map[$key];
    }

    return [
        'zona' => 'Sin zona',
        'nombre' => $sucursalNorm !== '' ? $sucursalNorm : 'Sin sucursal',
        'orden' => 9999
    ];
}

if (isset($_GET['exportar_activos_sin_pc_excel'])) {
    $filename = 'usuarios_activos_sin_pc_' . date('Y-m-d_H-i') . '.xls';

    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $stmtExportSinPc = $pdo->query("
        SELECT *
        FROM usuarios
        WHERE
            nombre IS NOT NULL
            AND TRIM(nombre) <> ''
            AND (
                bloqueado IS NULL
                OR TRIM(bloqueado) = ''
                OR LOWER(TRIM(bloqueado)) IN ('no', '0', 'activo')
            )
            AND (
                f_desvinculado IS NULL
                OR TRIM(f_desvinculado) = ''
                OR f_desvinculado = '0000-00-00'
            )
            AND TRIM(COALESCE(nombre_equipo, '')) = ''
            AND TRIM(COALESCE(mac_asig, '')) = ''
    ");
    $rowsExportSinPc = $stmtExportSinPc->fetchAll(PDO::FETCH_ASSOC);

    $mapSucursales = mapaOrdenSucursalesReporte($pdo);

    usort($rowsExportSinPc, function($a, $b) use ($mapSucursales) {
        $ia = infoSucursalReporte($mapSucursales, $a['sucursal'] ?? '');
        $ib = infoSucursalReporte($mapSucursales, $b['sucursal'] ?? '');

        return ((int)$ia['orden'] <=> (int)$ib['orden'])
            ?: strcasecmp((string)$ia['nombre'], (string)$ib['nombre'])
            ?: strcasecmp((string)($a['nombre'] ?? ''), (string)($b['nombre'] ?? ''));
    });

    echo "\xEF\xBB\xBF";
    echo '<!DOCTYPE html><html><head><meta charset="UTF-8">';
    echo '<style>
        body{font-family:Arial,Helvetica,sans-serif;}
        table{border-collapse:collapse;font-family:Arial,Helvetica,sans-serif;font-size:12px;}
        th{background:#111;color:#ffc107;font-weight:900;text-transform:uppercase;border:1px solid #555;padding:8px;}
        td{border:1px solid #ccc;padding:6px;mso-number-format:"\@";}
        .title{font-size:18px;font-weight:900;margin-bottom:6px;}
        .meta{font-size:12px;margin-bottom:12px;color:#444;}
        .zona{font-weight:900;background:#f8f9fa;}
        .sinpc{background:#fff8df;font-weight:900;color:#6b5200;}
    </style></head><body>';

    echo '<div class="title">Usuarios activos sin PC registrado</div>';
    echo '<div class="meta">Exportado: ' . h(date('d-m-Y H:i')) . ' · Total: ' . count($rowsExportSinPc) . ' · Ordenado por tabla sucursales</div>';

    echo '<table><thead><tr>';
    $titulos = [
        'Zona',
        'Orden sucursal',
        'Sucursal',
        'Nombre',
        'Cargo',
        'Área',
        'RUT',
        'Correo',
        'Anexo',
        'Estado PC',
        'Nombre equipo',
        'MAC asignada'
    ];

    foreach ($titulos as $t) {
        echo '<th>' . h($t) . '</th>';
    }
    echo '</tr></thead><tbody>';

    foreach ($rowsExportSinPc as $row) {
        $info = infoSucursalReporte($mapSucursales, $row['sucursal'] ?? '');
        $rut = trim((string)($row['rut'] ?? ''));
        $dv = trim((string)($row['dv'] ?? ''));
        $rutCompleto = $rut . ($dv !== '' ? '-' . $dv : '');

        echo '<tr>';
        echo '<td class="zona">' . h($info['zona']) . '</td>';
        echo '<td>' . h($info['orden']) . '</td>';
        echo '<td>' . h($info['nombre']) . '</td>';
        echo '<td>' . h($row['nombre'] ?? '') . '</td>';
        echo '<td>' . h($row['cargo'] ?? '') . '</td>';
        echo '<td>' . h($row['area'] ?? '') . '</td>';
        echo '<td>' . h($rutCompleto) . '</td>';
        echo '<td>' . h($row['correo'] ?? '') . '</td>';
        echo '<td>' . h($row['anexo'] ?? '') . '</td>';
        echo '<td class="sinpc">Sin PC registrado</td>';
        echo '<td>' . h($row['nombre_equipo'] ?? '') . '</td>';
        echo '<td>' . h($row['mac_asig'] ?? '') . '</td>';
        echo '</tr>';
    }

    echo '</tbody></table></body></html>';
    exit;
}



/* =========================================================
   AJAX: LA FICHA DE UN USUARIO PARA EL MAESTRO
   Se pide al abrir el maestro en vez de meter los 445 registros completos
   dentro del HTML, que sumaba casi 300 KB a una página que ya pesa.
   ========================================================= */
if (isset($_GET['action']) && $_GET['action'] === 'ficha_usuario') {
    header('Content-Type: application/json; charset=utf-8');

    /* La ficha trae la clave del correo y la del remoto: solo para quien puede
       editar. El rol soporte no tiene maestro, así que tampoco la necesita. */
    if (!$puedeEditarUsuarios) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'msg' => 'No tienes permisos para ver la ficha.']);
        exit;
    }

    $rutFicha = normalizarRut($_GET['rut'] ?? '');
    if ($rutFicha === '') {
        echo json_encode(['ok' => false, 'msg' => 'Falta el RUT.']);
        exit;
    }

    $stFicha = $pdo->prepare("SELECT * FROM usuarios WHERE rut = ? LIMIT 1");
    $stFicha->execute([$rutFicha]);
    $ficha = $stFicha->fetch(PDO::FETCH_ASSOC);
    if (!$ficha) {
        echo json_encode(['ok' => false, 'msg' => 'No se encontró el usuario.']);
        exit;
    }

    $ficha['sucursal'] = normalizarSucursalUsuario($ficha['sucursal'] ?? '');

    /*
       Los datos de remoto no viven en usuarios: se cruzan por nombre contra
       remotos.asignado_1, igual que en la lista de más abajo, y la IP sale de
       remotos.asignado_3.
    */
    $ficha['ip_remoto'] = '';
    try {
        $stRem = $pdo->query("
            SELECT usuario, servidor, tipo_conexion, usuario_sap, clave_remoto, asignado_1, asignado_3
            FROM remotos
            WHERE asignado_1 IS NOT NULL AND TRIM(asignado_1) <> ''
        ");
        $claveFicha = normalizarNombreCruceUsuarios($ficha['nombre'] ?? '');
        while ($claveFicha !== '' && ($r = $stRem->fetch(PDO::FETCH_ASSOC))) {
            if (normalizarNombreCruceUsuarios($r['asignado_1'] ?? '') !== $claveFicha) continue;

            if (trim((string)($ficha['usuario_remoto'] ?? '')) === '') $ficha['usuario_remoto'] = $r['usuario'] ?? '';
            if (trim((string)($ficha['servidor'] ?? '')) === '')       $ficha['servidor'] = $r['servidor'] ?? '';
            if (trim((string)($ficha['clave_remoto'] ?? '')) === '')   $ficha['clave_remoto'] = $r['clave_remoto'] ?? '';
            if (trim((string)($ficha['usuario_sap'] ?? '')) === '')    $ficha['usuario_sap'] = $r['usuario_sap'] ?? ($r['usuario'] ?? '');
            if (trim((string)($ficha['licencia_sap'] ?? '')) === '')   $ficha['licencia_sap'] = $r['tipo_conexion'] ?? '';
            $ficha['ip_remoto'] = trim((string)($r['asignado_3'] ?? ''));
            break;
        }
    } catch (Throwable $e) {
        // Sin remotos la ficha igual sirve.
    }

    /*
       Los equipos de la persona. En usuarios se guarda UNA sola MAC, pero la
       tabla equipos apunta al usuario por su nombre, así que la misma persona
       puede tener más de un PC (hoy hay seis casos con dos). Se devuelven todos
       para que la ficha los muestre y no queden invisibles.
    */
    $ficha['equipos'] = [];
    try {
        /* Se piden TODAS las columnas que la ficha deja editar. Si alguna no
           viniera, el formulario la mandaría vacía y al guardar se borraría. */
        $stEq = $pdo->query("
            SELECT mac, nombre_equipo, tipo_equipo, marca_modelo, numero_serie, windows, memoria, procesador,
                   tipo_disco, nlicencia, estado_equipo, fecha_compra, wifi, sucursal_usuario, usuario_asignado
            FROM equipos
            WHERE TRIM(COALESCE(usuario_asignado, '')) <> ''
            ORDER BY nombre_equipo ASC
        ");
        $claveEq = normalizarNombreCruceUsuarios($ficha['nombre'] ?? '');
        $macFicha = macKey((string)($ficha['mac_asig'] ?? ''));
        while ($claveEq !== '' && ($eq = $stEq->fetch(PDO::FETCH_ASSOC))) {
            if (normalizarNombreCruceUsuarios($eq['usuario_asignado'] ?? '') !== $claveEq) continue;
            /* Marca cuál es el que está registrado en la ficha del usuario. */
            $eq['es_de_la_ficha'] = ($macFicha !== '' && macKey((string)($eq['mac'] ?? '')) === $macFicha);
            $ficha['equipos'][] = $eq;
        }
    } catch (Throwable $e) {
        $ficha['equipos'] = [];
    }

    /*
       Sus compras: las carpetas de Gestión de compras que están enlazadas a su
       RUT, con los documentos de cada una.
    */
    $ficha['compras'] = [];
    try {
        $stC = $pdo->prepare("SELECT DISTINCT c.id, c.nombre, c.creado_en FROM compras_carpetas c
                                JOIN compras_carpetas_personas p ON p.carpeta_id = c.id
                               WHERE p.rut = ? ORDER BY c.creado_en DESC, c.nombre");
        $stC->execute([$rutFicha]);
        $stA = $pdo->prepare("SELECT id, nombre, bytes FROM compras_carpetas_archivos WHERE carpeta_id = ? ORDER BY nombre");
        foreach ($stC->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $stA->execute([(int)$c['id']]);
            $ficha['compras'][] = [
                'id' => (int)$c['id'],
                'nombre' => (string)$c['nombre'],
                'fecha' => (string)$c['creado_en'],
                'archivos' => $stA->fetchAll(PDO::FETCH_ASSOC),
            ];
        }
    } catch (Throwable $e) {
        /* Sin las tablas de carpetas, la persona no tiene compras: la ficha sigue. */
        $ficha['compras'] = [];
    }

    echo json_encode(['ok' => true, 'usuario' => $ficha], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/* =========================================================
   AJAX: VALIDAR MAC Y TRAER PC ASIGNADO
   ========================================================= */
if (isset($_GET['action']) && $_GET['action'] === 'validar_mac') {
    header('Content-Type: application/json; charset=utf-8');

    $mac = normalizarMac($_GET['mac'] ?? '');
    $rut_actual = normalizarRut($_GET['rut_actual'] ?? '');
    $nombre_actual = trim((string)($_GET['nombre_actual'] ?? ''));

    if ($mac === '') {
        echo json_encode(['ok' => false, 'msg' => 'MAC vacía o inválida']);
        exit;
    }

    $key = macKey($mac);

    $stmtEq = $pdo->prepare("SELECT mac, nombre_equipo, windows, memoria, procesador, tipo_equipo, marca_modelo, numero_serie, usuario_asignado, sucursal_usuario, area_usuario FROM equipos WHERE UPPER(REPLACE(REPLACE(REPLACE(mac, ':', ''), '-', ''), ' ', '')) = ? LIMIT 1");
    $stmtEq->execute([$key]);
    $equipo = $stmtEq->fetch(PDO::FETCH_ASSOC) ?: null;

    $stmtUser = $pdo->prepare("
        SELECT rut, dv, nombre, sucursal, area, cargo, nombre_equipo, mac_asig
        FROM usuarios
        WHERE UPPER(REPLACE(REPLACE(REPLACE(mac_asig, ':', ''), '-', ''), ' ', '')) = ?
          AND rut <> ?
          AND (
                bloqueado IS NULL
                OR TRIM(bloqueado) = ''
                OR LOWER(TRIM(bloqueado)) IN ('no', '0', 'activo')
          )
          AND (
                f_desvinculado IS NULL
                OR TRIM(f_desvinculado) = ''
                OR f_desvinculado = '0000-00-00'
          )
        LIMIT 1
    ");
    $stmtUser->execute([$key, $rut_actual]);
    $usuario = $stmtUser->fetch(PDO::FETCH_ASSOC) ?: null;

    echo json_encode([
        'ok' => true,
        'mac' => $mac,
        'equipo' => $equipo,
        'conflicto' => $usuario ? true : false,
        'usuario' => $usuario
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/* =========================================================
   ELIMINAR USUARIO
   ========================================================= */
if (isset($_GET['eliminar_rut'])) {
    requiereAdmin();
    $rut_eliminar = normalizarRut($_GET['eliminar_rut']);

    if ($rut_eliminar !== '') {
        $stmt = $pdo->prepare("DELETE FROM usuarios WHERE rut = ?");
        $stmt->execute([$rut_eliminar]);
    }

    header("Location: usuarios.php");
    exit;
}

/* =========================================================
   BLOQUEAR USUARIO DESDE LISTADO
   Permite bloquear usuarios activos directamente desde el listado.
   ========================================================= */
if (isset($_GET['bloquear_rut'])) {
    requiereAdmin();
    $rut_bloquear = normalizarRut($_GET['bloquear_rut']);
    $avisoBloqueo = 'Usuario bloqueado correctamente';

    if ($rut_bloquear !== '') {
        /* Antes de marcarlo se mira qué tenía, para liberarlo. */
        $antesBloqueo = usuarioAntesDeBloquear($pdo, $rut_bloquear);

        $stmt = $pdo->prepare("UPDATE usuarios SET bloqueado = 'SI' WHERE rut = ?");
        $stmt->execute([$rut_bloquear]);

        /* El anexo, el PC y el remoto vuelven a quedar disponibles. SAP y
           cotizador se quedan con la persona. */
        $liberado = $antesBloqueo ? liberarLoQueTeniaAlBloquear($pdo, $antesBloqueo) : [];
        if ($liberado) {
            $avisoBloqueo .= '. Quedó libre: ' . implode(', ', $liberado);
        }
    }

    header("Location: usuarios.php?msg=" . urlencode($avisoBloqueo));
    exit;
}

/* =========================================================
   DESBLOQUEAR USUARIO DESDE LISTADO
   Permite reactivar usuarios bloqueados sin entrar a phpMyAdmin.
   ========================================================= */
if (isset($_GET['desbloquear_rut'])) {
    requiereAdmin();
    $rut_desbloquear = normalizarRut($_GET['desbloquear_rut']);

    if ($rut_desbloquear !== '') {
        $stmt = $pdo->prepare("UPDATE usuarios SET bloqueado = 'No' WHERE rut = ?");
        $stmt->execute([$rut_desbloquear]);
    }

    header("Location: usuarios.php?ver=bloqueados&msg=Usuario desbloqueado correctamente");
    exit;
}

/* =========================================================
   GUARDAR / ACTUALIZAR USUARIO
   ========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requiereAdmin();
    $rut_original = normalizarRut($_POST['rut_original'] ?? '');
    $forzar_reasignar_mac = ($_POST['forzar_reasignar_mac'] ?? '0') === '1';
    $datos = [];

    foreach ($campos_usuario as $campo) {
        $datos[$campo] = valorPost($campo);
    }

    /*
        Campo virtual del formulario:
        No pertenece a usuarios, se guarda en remotos.asignado_3.
    */
    $ip_remoto_manual = valorPost('ip_remoto');

    $datos['rut'] = normalizarRut($datos['rut']);
    $datos['dv'] = strtoupper(trim($datos['dv']));

    /*
        RUT opcional:
        - Si es usuario nuevo y no se ingresa RUT, se crea uno provisorio interno.
        - Si es edición y el campo viene vacío, conserva el RUT original.
    */
    if ($datos['rut'] === '') {
        if ($rut_original !== '') {
            $datos['rut'] = $rut_original;
            if ($datos['dv'] === '') $datos['dv'] = '0';
        } else {
            [$rutProv, $dvProv] = generarRutProvisorio($pdo);
            $datos['rut'] = $rutProv;
            $datos['dv'] = $dvProv;
        }
    }

    if ($datos['dv'] === '') {
        $datos['dv'] = '0';
    }

    $datos['bloqueado'] = $datos['bloqueado'] !== '' ? $datos['bloqueado'] : 'No';
    $datos['sucursal'] = normalizarSucursalUsuario($datos['sucursal'] ?? '');
    $datos['mac_asig'] = normalizarMac($datos['mac_asig']);

    foreach (['fecha_ingreso', 'f_desvinculado', 'fecha_entrega_celular'] as $campo_fecha) {
        if (($datos[$campo_fecha] ?? '') === '') {
            $datos[$campo_fecha] = null;
        }
    }

    /* Cómo quedaba la persona antes de guardar: con qué anexo (si se lo cambian, el
       anterior vuelve a estar disponible) y si estaba bloqueada o no (para saber si
       en este guardado recién se bloqueó). */
    $anexo_anterior_usuario = '';
    $bloqueado_anterior_usuario = '';
    $liberadoAlBloquear = [];
    if ($rut_original !== '') {
        try {
            $stAnexoAntes = $pdo->prepare("
                SELECT TRIM(COALESCE(anexo, '')) AS anexo, TRIM(COALESCE(bloqueado, '')) AS bloqueado
                FROM usuarios WHERE rut = ? LIMIT 1
            ");
            $stAnexoAntes->execute([$rut_original]);
            $filaAntes = $stAnexoAntes->fetch(PDO::FETCH_ASSOC) ?: [];
            $anexo_anterior_usuario = (string)($filaAntes['anexo'] ?? '');
            $bloqueado_anterior_usuario = (string)($filaAntes['bloqueado'] ?? '');
        } catch (Throwable $e) {
            $anexo_anterior_usuario = '';
        }
    }

    /* Seguridad de servidor: una MAC no puede quedar en dos usuarios. */
    if ($datos['mac_asig'] !== '') {
        $mac_key = macKey($datos['mac_asig']);
        $rut_para_excluir = $rut_original !== '' ? $rut_original : $datos['rut'];

        $stmt_conf = $pdo->prepare("
            SELECT rut, nombre, sucursal, area, nombre_equipo
            FROM usuarios
            WHERE UPPER(REPLACE(REPLACE(REPLACE(mac_asig, ':', ''), '-', ''), ' ', '')) = ?
              AND rut <> ?
              AND (
                    bloqueado IS NULL
                    OR TRIM(bloqueado) = ''
                    OR LOWER(TRIM(bloqueado)) IN ('no', '0', 'activo')
              )
            LIMIT 1
        ");
        $stmt_conf->execute([$mac_key, $rut_para_excluir]);
        $usuario_conflicto = $stmt_conf->fetch(PDO::FETCH_ASSOC);

        if ($usuario_conflicto && !$forzar_reasignar_mac) {
            die('MAC_DUPLICADA: esta MAC ya está asignada a ' . h($usuario_conflicto['nombre'] ?? 'otro usuario') . '. Vuelve al formulario y usa el botón Desvincular y asignar.');
        }

        if ($usuario_conflicto && $forzar_reasignar_mac) {
            $stmt_limpia = $pdo->prepare("UPDATE usuarios SET mac_asig='', nombre_equipo='', windows='', procesador='', memoria='', tipo_equipo='' WHERE UPPER(REPLACE(REPLACE(REPLACE(mac_asig, ':', ''), '-', ''), ' ', '')) = ? AND rut <> ?");
            $stmt_limpia->execute([$mac_key, $rut_para_excluir]);
        }
    }

    if ($rut_original === '') {
        $cols = implode(', ', $campos_usuario);
        $marks = implode(', ', array_fill(0, count($campos_usuario), '?'));
        $stmt = $pdo->prepare("INSERT INTO usuarios ($cols) VALUES ($marks)");
        $stmt->execute(array_map(fn($c) => $datos[$c], $campos_usuario));
    } else {
        $sets = implode(', ', array_map(fn($c) => "$c = ?", $campos_usuario));
        $stmt = $pdo->prepare("UPDATE usuarios SET $sets WHERE rut = ?");
        $params = array_map(fn($c) => $datos[$c], $campos_usuario);
        $params[] = $rut_original;
        $stmt->execute($params);
    }

    /*
       El maestro de anexos queda al día: el que se le entregó pasa a OCUPADO con su
       nombre y el que dejó vuelve a quedar disponible. Así esta pantalla y el mapa
       relacional muestran lo mismo, porque las dos leen esa tabla.
    */
    /*
       Un anexo lo puede tener una sola persona. Si el que se le entregó lo tenía
       otro, se le quita: en la pantalla ya se avisó de quién era y se confirmó. Es
       lo mismo que se hace con el PC cuando viene de otra persona.
    */
    $anexoQuitadoA = quitarAnexoAOtros($pdo, $datos['anexo'] ?? '', $datos['nombre'] ?? '');

    sincronizarAnexos($pdo, [$datos['anexo'] ?? '', $anexo_anterior_usuario]);

    /*
       Si en este guardado la persona quedó bloqueada, se libera lo que tenía: el
       anexo, el PC y el remoto (la credencial no se borra, queda sin asignado).
       SAP y cotizador se quedan con ella. Solo corre cuando ANTES estaba activa,
       para no repetirlo cada vez que se guarda a alguien ya bloqueado.
    */
    $quedoBloqueadoAhora = estaBloqueadoValor($datos['bloqueado'] ?? '');
    $estabaBloqueadoAntes = estaBloqueadoValor($bloqueado_anterior_usuario);

    if ($quedoBloqueadoAhora && !$estabaBloqueadoAntes) {
        $antesBloqueo = usuarioAntesDeBloquear($pdo, $rut_original !== '' ? $rut_original : $datos['rut']);
        $liberadoAlBloquear = $antesBloqueo ? liberarLoQueTeniaAlBloquear($pdo, $antesBloqueo) : [];
    }

    /*
       Mantener tabla equipos sincronizada con el usuario asociado por nombre.
       La fecha y el origen de la asignación se tocan SOLO si el equipo cambia de
       persona: guardar de nuevo a alguien que ya lo tenía no debe borrar cuándo se
       le entregó.
    */
    if ($datos['mac_asig'] !== '') {
        $stmt_eq = $pdo->prepare("
            UPDATE equipos
            SET usuario_asignado = ?,
                sucursal_usuario = ?,
                area_usuario = ?,
                fecha_asignacion = CASE WHEN LOWER(TRIM(COALESCE(usuario_asignado, ''))) = LOWER(TRIM(?))
                                        THEN fecha_asignacion ELSE CURDATE() END,
                origen_asignacion = CASE WHEN LOWER(TRIM(COALESCE(usuario_asignado, ''))) = LOWER(TRIM(?))
                                         THEN origen_asignacion ELSE 'Manual usuarios.php' END
            WHERE UPPER(REPLACE(REPLACE(REPLACE(mac, ':', ''), '-', ''), ' ', '')) = ?
        ");
        $stmt_eq->execute([
            $datos['nombre'],
            $datos['sucursal'],
            $datos['area'],
            $datos['nombre'],
            $datos['nombre'],
            macKey($datos['mac_asig'])
        ]);
    }

    /*
       EL PC DESDE LA FICHA DEL USUARIO
       La ficha edita el computador completo, con los datos que solo viven en la
       tabla equipos (marca, serie, disco, licencia de Windows, estado y fecha de
       compra). Si esa MAC ya está en el inventario se actualiza; si no, se crea.
       Es lo mismo que hace el mapa relacional al guardar un PC.
    */
    if (isset($_POST['ficha_pc']) && $datos['mac_asig'] !== '') {
        try {
            $extraEquipo = [
                'nombre_equipo'    => $datos['nombre_equipo'],
                'tipo_equipo'      => $datos['tipo_equipo'],
                'procesador'       => $datos['procesador'],
                'memoria'          => $datos['memoria'],
                'windows'          => $datos['windows'],
                'wifi'             => $datos['tarjeta_wifi'],
                'marca_modelo'     => valorPost('eq_marca_modelo'),
                'numero_serie'     => valorPost('eq_numero_serie'),
                'tipo_disco'       => valorPost('eq_tipo_disco'),
                'nlicencia'        => valorPost('eq_nlicencia'),
                'estado_equipo'    => valorPost('eq_estado_equipo'),
                'usuario_asignado' => $datos['nombre'],
                'sucursal_usuario' => $datos['sucursal'],
                'area_usuario'     => $datos['area'],
            ];
            $fechaCompraEq = valorPost('eq_fecha_compra');
            $extraEquipo['fecha_compra'] = ($fechaCompraEq !== '' && $fechaCompraEq !== '0000-00-00') ? $fechaCompraEq : null;

            $claveMacEq = macKey($datos['mac_asig']);
            $stExiste = $pdo->prepare("SELECT id, usuario_asignado FROM equipos WHERE UPPER(REPLACE(REPLACE(REPLACE(mac, ':', ''), '-', ''), ' ', '')) = ? LIMIT 1");
            $stExiste->execute([$claveMacEq]);
            $filaEquipo = $stExiste->fetch(PDO::FETCH_ASSOC);
            $idEquipo = (int)($filaEquipo['id'] ?? 0);

            /*
               La fecha y el origen de la asignación solo se tocan cuando el equipo
               cambia de manos. Si ya era de esta persona, guardar de nuevo no debe
               borrar cuándo se le entregó.
            */
            $eraDeOtro = normalizarNombreCruceUsuarios($filaEquipo['usuario_asignado'] ?? '')
                         !== normalizarNombreCruceUsuarios($datos['nombre']);
            if ($idEquipo === 0 || $eraDeOtro) {
                $extraEquipo['fecha_asignacion'] = date('Y-m-d');
                $extraEquipo['origen_asignacion'] = 'Ficha usuarios.php';
            }

            if ($idEquipo > 0) {
                $sets = [];
                $vals = [];
                foreach ($extraEquipo as $campo => $valor) {
                    $sets[] = "`$campo` = ?";
                    $vals[] = $valor;
                }
                $vals[] = $idEquipo;
                $pdo->prepare("UPDATE equipos SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
            } else {
                $extraEquipo['mac'] = $datos['mac_asig'];
                $cols = implode(', ', array_map(fn($c) => "`$c`", array_keys($extraEquipo)));
                $marcasEq = implode(', ', array_fill(0, count($extraEquipo), '?'));
                $pdo->prepare("INSERT INTO equipos ($cols) VALUES ($marcasEq)")->execute(array_values($extraEquipo));
            }
        } catch (Throwable $e) {
            // Si falla el inventario, el usuario ya quedó guardado: no se bloquea.
        }
    }

    /*
        Mantener tabla remotos sincronizada desde el CRUD de usuarios.
        - usuario / usuario_sap / servidor / clave_remoto se siguen guardando en usuarios.
        - ip_remoto se guarda realmente en remotos.asignado_3.
        - Si el remoto ya existe para ese nombre, se actualiza.
        - Si no existe y hay datos SAP/remoto, se crea el registro.
    */
    $hay_datos_remoto = (
        trim((string)($datos['usuario_remoto'] ?? '')) !== '' ||
        trim((string)($datos['usuario_sap'] ?? '')) !== '' ||
        trim((string)($datos['servidor'] ?? '')) !== '' ||
        trim((string)($datos['clave_remoto'] ?? '')) !== '' ||
        trim((string)($datos['licencia_sap'] ?? '')) !== '' ||
        trim((string)$ip_remoto_manual) !== ''
    );

    /* A una persona bloqueada no se le vuelve a poner la credencial: al bloquearla
       el remoto quedó sin asignado y así se queda. */
    if ($hay_datos_remoto && trim((string)($datos['nombre'] ?? '')) !== ''
        && !estaBloqueadoValor($datos['bloqueado'] ?? '')) {
        try {
            $nombre_usuario_remoto = trim((string)$datos['nombre']);
            $usuario_remoto_val = trim((string)($datos['usuario_remoto'] ?: $datos['usuario_sap']));
            $usuario_sap_val = trim((string)($datos['usuario_sap'] ?: $datos['usuario_remoto']));
            $servidor_val = trim((string)$datos['servidor']);
            $clave_val = trim((string)$datos['clave_remoto']);
            $licencia_val = trim((string)$datos['licencia_sap']);
            $sucursal_val = trim((string)$datos['sucursal']);
            $ip_remoto_val = trim((string)$ip_remoto_manual);

            /*
               Primero se busca el remoto de ESTA persona. Antes se buscaba también
               por usuario o usuario_sap sin mirar de quién era la fila: si dos filas
               comparten el mismo usuario RDP —pasa en los datos— se terminaba
               escribiendo encima del remoto de otra persona. Ahora una fila que ya
               tiene dueño no se toca nunca.
            */
            $stmt_buscar_remoto = $pdo->prepare("
                SELECT id
                FROM remotos
                WHERE LOWER(TRIM(asignado_1)) = LOWER(TRIM(?))
                ORDER BY id ASC
                LIMIT 1
            ");
            $stmt_buscar_remoto->execute([$nombre_usuario_remoto]);
            $remoto_id = $stmt_buscar_remoto->fetchColumn();

            /* Si no tiene remoto propio, se adopta una credencial que no sea de
               nadie y que calce con el usuario RDP o el usuario SAP. */
            if (!$remoto_id) {
                $stmt_libre_remoto = $pdo->prepare("
                    SELECT id
                    FROM remotos
                    WHERE TRIM(COALESCE(asignado_1, '')) = ''
                      AND (
                            (usuario <> '' AND usuario = ?)
                         OR (usuario_sap <> '' AND usuario_sap = ?)
                      )
                    ORDER BY id ASC
                    LIMIT 1
                ");
                $stmt_libre_remoto->execute([$usuario_remoto_val, $usuario_sap_val]);
                $remoto_id = $stmt_libre_remoto->fetchColumn();
            }

            if ($remoto_id) {
                $stmt_remoto = $pdo->prepare("
                    UPDATE remotos
                    SET
                        usuario = ?,
                        servidor = ?,
                        tipo_conexion = ?,
                        usuario_sap = ?,
                        clave_remoto = ?,
                        clave_sap = ?,
                        asignado_1 = ?,
                        asignado_2 = ?,
                        asignado_3 = ?
                    WHERE id = ?
                ");
                $stmt_remoto->execute([
                    $usuario_remoto_val,
                    $servidor_val,
                    $licencia_val,
                    $usuario_sap_val,
                    $clave_val,
                    $clave_val,
                    $nombre_usuario_remoto,
                    $sucursal_val,
                    $ip_remoto_val,
                    $remoto_id
                ]);
            } else {
                $stmt_remoto = $pdo->prepare("
                    INSERT INTO remotos
                    (usuario, servidor, tipo_conexion, usuario_sap, clave_remoto, clave_sap, asignado_1, asignado_2, asignado_3)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt_remoto->execute([
                    $usuario_remoto_val,
                    $servidor_val,
                    $licencia_val,
                    $usuario_sap_val,
                    $clave_val,
                    $clave_val,
                    $nombre_usuario_remoto,
                    $sucursal_val,
                    $ip_remoto_val
                ]);
            }
        } catch (PDOException $e) {
            // Si remotos no existe o cambia su estructura, no bloquea el guardado del usuario.
        }

        /* La clave es de la CUENTA: si otra gente entra con la misma cuenta RDP, le
           queda igual a todos. El servidor y la IP NO se copian a propósito: la misma
           cuenta puede estar en terminal servers distintos y cada persona entra por el
           suyo (Talca03 la usan tres personas en TS2, TS3 y TS4). */
        sincronizarClaveRemota($pdo, $usuario_remoto_val, $clave_val, $servidor_val, $ip_remoto_val, $nombre_usuario_remoto);
        /* SAP no se sincroniza desde acá: en esta ficha $clave_val es la clave del
           remoto, no la de SAP, y propagarla pisaría claves buenas. La clave de SAP
           se sincroniza donde sí se escribe: la vista conectada y el maestro. */
    }

    /* Un aviso arriba del listado: al guardar desde el maestro la ventana se
       cierra y sin esto no se ve que el cambio quedó. */
    $nombreGuardado = trim((string)($datos['nombre'] ?? ''));
    $avisoGuardado = ($rut_original === '' ? 'Usuario creado' : 'Cambios guardados')
        . ($nombreGuardado !== '' ? ': ' . $nombreGuardado : '.');

    /* Si el anexo se le quitó a otra persona, se dice. */
    if (!empty($anexoQuitadoA)) {
        $avisoGuardado .= ' · ' . avisoAnexoQuitado($anexoQuitadoA);
    }

    /* Si con este guardado quedó bloqueada, se dice qué quedó libre. */
    if (!empty($liberadoAlBloquear)) {
        $avisoGuardado .= ' · Quedó bloqueado y se liberó: ' . implode(', ', $liberadoAlBloquear);
    }

    /* Si se editó desde la vista de bloqueados, se vuelve a esa vista. */
    $volverVer = ($_POST['ver'] ?? '') === 'bloqueados' ? 'ver=bloqueados&' : '';

    header("Location: usuarios.php?" . $volverVer . "msg=" . rawurlencode($avisoGuardado));
    exit;
}

/* =========================================================
   MODO DE LISTADO: activos / bloqueados
   ========================================================= */
$modo_listado = trim((string)($_GET['ver'] ?? 'activos'));
if (!in_array($modo_listado, ['activos', 'bloqueados'], true)) {
    $modo_listado = 'activos';
}

$total_activos_global = 0;
$total_bloqueados_global = 0;
try {
    $total_activos_global = (int)$pdo->query("
        SELECT COUNT(*)
        FROM usuarios
        WHERE nombre IS NOT NULL
          AND TRIM(nombre) <> ''
          AND (
              bloqueado IS NULL
              OR TRIM(bloqueado) = ''
              OR LOWER(TRIM(bloqueado)) IN ('no', '0', 'activo')
          )
    ")->fetchColumn();

    $total_bloqueados_global = (int)$pdo->query("
        SELECT COUNT(*)
        FROM usuarios
        WHERE nombre IS NOT NULL
          AND TRIM(nombre) <> ''
          AND LOWER(TRIM(bloqueado)) IN ('si', 'sí', '1', 'bloqueado')
    ")->fetchColumn();
} catch (PDOException $e) {
    $total_activos_global = 0;
    $total_bloqueados_global = 0;
}

/* =========================================================
   LECTURA DE USUARIOS
   Carga usuarios y agrega IP remota desde remotos.asignado_3
   ========================================================= */
$usuarios = [];

try {
    if ($modo_listado === 'bloqueados') {
        $stmt = $pdo->query("
            SELECT *
            FROM usuarios
            WHERE
                nombre IS NOT NULL
                AND TRIM(nombre) <> ''
                AND LOWER(TRIM(bloqueado)) IN ('si', 'sí', '1', 'bloqueado')
            ORDER BY nombre ASC
        ");
    } else {
        $stmt = $pdo->query("
            SELECT *
            FROM usuarios
            WHERE
                nombre IS NOT NULL
                AND TRIM(nombre) <> ''
                AND (
                    bloqueado IS NULL
                    OR TRIM(bloqueado) = ''
                    OR LOWER(TRIM(bloqueado)) IN ('no', '0', 'activo')
                )
            ORDER BY nombre ASC
        ");
    }

    $usuarios = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /*
        La tabla usuarios guarda los campos SAP/remoto principales,
        pero la IP del remoto está en remotos.asignado_3.
        Se agrega como campo virtual ip_remoto para mostrarlo en el CRUD.
    */
    $remotosPorNombre = [];

    try {
        $stmtRem = $pdo->query("
            SELECT
                usuario,
                servidor,
                tipo_conexion,
                usuario_sap,
                clave_remoto,
                asignado_1,
                asignado_3
            FROM remotos
            WHERE asignado_1 IS NOT NULL
              AND TRIM(asignado_1) <> ''
        ");

        while ($r = $stmtRem->fetch(PDO::FETCH_ASSOC)) {
            $key = normalizarNombreCruceUsuarios($r['asignado_1'] ?? '');
            if ($key !== '' && !isset($remotosPorNombre[$key])) {
                $remotosPorNombre[$key] = $r;
            }
        }
    } catch (PDOException $e) {
        $remotosPorNombre = [];
    }

    foreach ($usuarios as &$u) {
        $u['sucursal'] = normalizarSucursalUsuario($u['sucursal'] ?? '');
        $u['ip_remoto'] = '';

        $keyUser = normalizarNombreCruceUsuarios($u['nombre'] ?? '');
        if ($keyUser === '' || !isset($remotosPorNombre[$keyUser])) {
            continue;
        }

        $r = $remotosPorNombre[$keyUser];

        if (trim((string)($u['usuario_remoto'] ?? '')) === '') {
            $u['usuario_remoto'] = $r['usuario'] ?? '';
        }

        if (trim((string)($u['servidor'] ?? '')) === '') {
            $u['servidor'] = $r['servidor'] ?? '';
        }

        if (trim((string)($u['clave_remoto'] ?? '')) === '') {
            $u['clave_remoto'] = $r['clave_remoto'] ?? '';
        }

        if (trim((string)($u['usuario_sap'] ?? '')) === '') {
            $u['usuario_sap'] = $r['usuario_sap'] ?? ($r['usuario'] ?? '');
        }

        if (trim((string)($u['licencia_sap'] ?? '')) === '') {
            $u['licencia_sap'] = $r['tipo_conexion'] ?? '';
        }

        $u['ip_remoto'] = trim((string)($r['asignado_3'] ?? ''));
    }
    unset($u);

} catch (PDOException $e) {
    $usuarios = [];
}

$equipos_disponibles = [];
try {
    $stmtEqList = $pdo->query("SELECT mac, nombre_equipo, windows, memoria, procesador, tipo_equipo, marca_modelo, numero_serie, usuario_asignado, sucursal_usuario, area_usuario FROM equipos ORDER BY nombre_equipo ASC");
    $equipos_disponibles = $stmtEqList->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $equipos_disponibles = [];
}

/*
   El maestro de anexos telefónicos, igual que en el mapa relacional: el anexo no
   se escribe a mano, se elige del catálogo. Un anexo está LIBRE cuando ninguna
   persona lo tiene en usuarios.anexo; el "es el suyo" se decide en la pantalla
   comparando el nombre, así el mismo catálogo sirve para cualquier persona.
   Si la tabla no existiera, la pantalla sigue funcionando sin el catálogo.
*/
$anexos_maestro_lista = [];
try {
    /* Una fila por anexo con todos los que lo tienen juntos: un compartido (una
       recepción) lo tienen varios, y con un JOIN salía repetido una vez por cada
       uno. "compartido" dice que se le puede dar a una persona más. */
    asegurarColumnasAnexos($pdo);
    $stmtAnexos = $pdo->query("
        SELECT a.anexo, a.sucursal, a.nombre_excel, a.mac,
               TRIM(COALESCE(a.estado_excel, '')) AS estado_excel,
               COALESCE(a.compartido, 0) AS compartido,
               TRIM(COALESCE((
                   SELECT GROUP_CONCAT(TRIM(u.nombre) ORDER BY u.nombre SEPARATOR ', ')
                   FROM usuarios u
                   WHERE TRIM(u.anexo) COLLATE utf8mb4_general_ci = TRIM(a.anexo) COLLATE utf8mb4_general_ci
               ), '')) AS asignado
        FROM anexos_maestro a
        WHERE TRIM(COALESCE(a.anexo, '')) <> ''
        ORDER BY CAST(a.anexo AS UNSIGNED) ASC, a.anexo ASC
    ");
    $anexos_maestro_lista = $stmtAnexos->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $anexos_maestro_lista = [];
}

/*
   El maestro de remotos: los usuarios de escritorio remoto ya creados, con su
   servidor, IP, clave y a quién se le entregó. Sirve para elegir uno en la ficha
   sin escribirlo a mano, igual que en el mapa relacional. Una misma credencial
   puede quedar con más de una persona: eso el mapa lo permite y acá también.
*/
$remotos_maestro_lista = [];
try {
    $stmtRemotos = $pdo->query("
        SELECT usuario, servidor, tipo_conexion, clave_remoto,
               TRIM(COALESCE(asignado_1, '')) AS quien,
               TRIM(COALESCE(asignado_2, '')) AS sucursal,
               TRIM(COALESCE(asignado_3, '')) AS ip
        FROM remotos
        WHERE TRIM(COALESCE(usuario, '')) <> ''
        ORDER BY usuario ASC
    ");
    $remotos_maestro_lista = $stmtRemotos->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $remotos_maestro_lista = [];
}

/*
   El maestro de impresoras, para poder asignarle otra a la persona sin escribir a
   mano la línea de "impresora asignada".
*/
$impresoras_maestro_lista = [];
try {
    $stmtImp = $pdo->query("
        SELECT sucursal, ubicacion_fisica, hh, ip, numero_serie, tipo_uso, modelo
        FROM impresoras
        ORDER BY sucursal ASC, ubicacion_fisica ASC, hh ASC
    ");
    $impresoras_maestro_lista = $stmtImp->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $impresoras_maestro_lista = [];
}


function unicoOrdenado($datos, $campo) {
    $vals = [];
    foreach ($datos as $d) {
        $v = trim((string)($d[$campo] ?? ''));
        if ($v !== '' && strtoupper($v) !== 'NULL' && !in_array($v, $vals)) {
            $vals[] = $v;
        }
    }
    natcasesort($vals);
    return array_values($vals);
}

$areas_unicas = unicoOrdenado($usuarios, 'area');
$sucursales_unicas = $sucursales_opciones;
$cargos_unicos = unicoOrdenado($usuarios, 'cargo');


/* =========================================================
   AUTOCARGA DESDE MAPA RELACIONAL
   Permite abrir usuarios.php?rut=...&buscar=... y cargar
   automáticamente el usuario en el CRUD izquierdo.
   ========================================================= */
$buscar_auto_usuario = trim((string)($_GET['buscar'] ?? $_GET['rut'] ?? ''));
$rut_auto_usuario = normalizarRut($_GET['rut'] ?? '');
$usuario_auto_mapa = null;

if ($buscar_auto_usuario !== '' || $rut_auto_usuario !== '') {
    $q_texto = normalizarNombreCruceUsuarios($buscar_auto_usuario);
    $q_num = preg_replace('/\D+/', '', $buscar_auto_usuario);
    $rut_num = preg_replace('/\D+/', '', $rut_auto_usuario);

    foreach ($usuarios as $u) {
        $u_rut = preg_replace('/\D+/', '', normalizarRut($u['rut'] ?? ''));
        $u_dv = preg_replace('/[^0-9Kk]+/', '', (string)($u['dv'] ?? ''));
        $u_rut_dv = $u_rut . strtoupper($u_dv);
        $u_nombre_norm = normalizarNombreCruceUsuarios($u['nombre'] ?? '');
        $u_correo_norm = normalizarNombreCruceUsuarios($u['correo'] ?? '');

        $match_rut = false;
        if ($rut_num !== '' && $u_rut !== '' && $u_rut === $rut_num) $match_rut = true;
        if ($q_num !== '' && $u_rut !== '' && ($u_rut === $q_num || strpos($u_rut_dv, strtoupper($q_num)) !== false)) $match_rut = true;

        $match_texto = false;
        if ($q_texto !== '') {
            if ($u_nombre_norm !== '' && strpos($u_nombre_norm, $q_texto) !== false) $match_texto = true;
            if ($u_correo_norm !== '' && strpos($u_correo_norm, $q_texto) !== false) $match_texto = true;
        }

        if ($match_rut || $match_texto) {
            $usuario_auto_mapa = $u;
            break;
        }
    }
}

?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Usuarios - Soporte IT</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <link rel="stylesheet" href="css/estilos.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

    <style>
        :root {
            --black: #111;
            --yellow: #ffc107;
            --cyan: #17a2b8;
            --red: #dc3545;
            --green: #28a745;
            --gray-bg: #f1f3f6;
            --muted: #666;
            --border: #111;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--gray-bg);
            color: #111;
            font-family: Arial, Helvetica, sans-serif;
            overflow: hidden;
        }

        /* La barra lateral se carga desde sidebar.php y el ancho/margen lo maneja css/estilos.css.
           Por eso usuarios.php ya no usa .layout con columnas fijas. */
        .main-content {
            height: 100vh;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            background: var(--gray-bg);
        }

        .topbar {
            height: 72px;
            background: #fff;
            border-bottom: 1px solid #ddd;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 30px;
            flex: 0 0 auto;
        }

        .topbar h1 {
            margin: 0;
            font-size: 21px;
            font-weight: 900;
        }

        .topbar p {
            margin: 4px 0 0 0;
            font-size: 13px;
            color: #555;
        }

        .top-actions {
            display: flex;
            gap: 12px;
            align-items: center;
        }

        .top-pill {
            height: 40px;
            padding: 0 18px;
            border-radius: 999px;
            border: none;
            font-weight: 900;
            text-transform: uppercase;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            text-decoration: none;
            cursor: pointer;
            font-size: 13px;
        }

        .top-pill.cyan {
            background: var(--cyan);
            color: #fff;
        }

        .top-pill.green {
            background: var(--green);
            color: #fff;
        }

        .top-pill.yellow {
            background: var(--yellow);
            color: #111;
        }

        .top-pill.black {
            background: #111;
            color: var(--yellow);
            border: 1px solid var(--yellow);
        }

        .top-pill.red {
            background: var(--red);
            color: #fff;
        }

        .top-pill.active-filter {
            box-shadow: 0 0 0 3px rgba(255,193,7,.22);
        }

        .page {
            height: calc(100vh - 72px);
            overflow: hidden;
            padding: 26px 30px 18px 30px;
            display: grid;
            grid-template-columns: 400px minmax(0, 1fr);
            gap: 24px;
            align-items: start;
        }

        .left-column,
        .right-column {
            min-height: 0;
            height: 100%;
        }

        .left-column {
            overflow-y: auto;
            padding-right: 8px;
        }

        .right-column {
            overflow: hidden;
        }

        .box {
            background: #fff;
            border-radius: 12px;
            border-top: 5px solid #111;
            box-shadow: 0 4px 14px rgba(0,0,0,.05);
            padding: 20px;
            margin-bottom: 14px;
        }

        .box h2 {
            margin: 0 0 14px 0;
            font-size: 18px;
            font-weight: 900;
            text-transform: uppercase;
            border-bottom: 1px solid #e6e6e6;
            padding-bottom: 10px;
        }

        .section-title {
            grid-column: 1 / -1;
            background: #f8f9fa;
            border-left: 4px solid var(--yellow);
            color: #111;
            padding: 9px 10px;
            font-size: 12px;
            font-weight: 900;
            text-transform: uppercase;
            margin-top: 4px;
        }

        #formUsuario {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 11px 12px;
        }

        .form-group {
            min-width: 0;
        }

        .span-2 {
            grid-column: 1 / -1;
        }

        .form-group label {
            display: block;
            font-size: 11px;
            font-weight: 900;
            color: #555;
            text-transform: uppercase;
            margin-bottom: 6px;
            letter-spacing: .3px;
        }

        .form-control {
            width: 100%;
            height: 40px;
            border: 1px solid #d0d0d0;
            border-radius: 7px;
            padding: 0 11px;
            font-weight: 700;
            background: #fff;
            outline: none;
        }

        .form-control:focus {
            border-color: var(--yellow);
            box-shadow: 0 0 0 3px rgba(255,193,7,.12);
        }

        .correo-help-box {
            display: flex;
            align-items: center;
            gap: 8px;
            border: 1px solid #ffe08a;
            background: #fff8df;
            color: #5d4700;
            border-radius: 9px;
            padding: 10px 11px;
            font-size: 11px;
            font-weight: 800;
            line-height: 1.3;
        }

        .correo-help-box i {
            color: #111;
            font-size: 14px;
        }

        .crud-actions {
            grid-column: 1 / -1;
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            margin-top: 8px;
        }

        .crud-actions .delete-row {
            grid-column: 1 / -1;
        }

        .btn {
            height: 46px;
            border: none;
            border-radius: 8px;
            font-weight: 900;
            text-transform: uppercase;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            text-decoration: none;
        }

        .btn-save {
            background: var(--yellow);
            color: #111;
        }

        .btn-clear {
            background: #111;
            color: #fff;
        }

        .btn-delete {
            background: var(--red);
            color: #fff;
            width: 100%;
            display: none;
        }

        .summary-box {
            border-top-color: var(--yellow);
        }

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 10px;
        }

        .summary-card {
            border: 1px solid #eee;
            border-left: 4px solid var(--cyan);
            border-radius: 10px;
            padding: 10px;
            background: #fafafa;
        }

        .summary-card b {
            display: block;
            font-size: 20px;
            font-weight: 900;
        }

        .summary-card span {
            display: block;
            margin-top: 2px;
            color: #555;
            font-size: 11px;
            font-weight: 800;
        }

        .list-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 18px;
            margin-bottom: 12px;
        }

        .list-header h2 {
            margin: 0;
            font-size: 22px;
            text-transform: uppercase;
            font-weight: 900;
        }

        .list-header p {
            margin: 4px 0 0 0;
            color: #555;
            font-size: 13px;
        }

        .filters-top {
            display: grid;
            grid-template-columns: minmax(480px, 1fr) auto;
            gap: 12px;
            margin-bottom: 16px;
        }

        .search-wrap {
            position: relative;
        }

        .search-wrap i {
            position: absolute;
            left: 15px;
            top: 50%;
            transform: translateY(-50%);
            color: #888;
            font-size: 18px;
        }

        .search-wrap input {
            width: 100%;
            height: 46px;
            border-radius: 999px;
            border: 1px solid #d6d6d6;
            padding: 0 18px 0 44px;
            font-weight: 800;
            outline: none;
            background: #fff;
        }

        .btn-reset {
            height: 46px;
            padding: 0 22px;
            border-radius: 999px;
            border: 1px solid #d6d6d6;
            background: #fff;
            font-weight: 900;
            text-transform: uppercase;
            cursor: pointer;
        }

        .user-list-box {
            background: transparent;
            border: none;
            box-shadow: none;
            padding: 0;
            margin: 0;
            height: 100%;
            overflow: hidden;
        }

        .table-scroll {
            height: calc(100vh - 245px);
            overflow-y: auto;
            overflow-x: hidden;
            padding-right: 8px;
        }

        table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0 9px;
            table-layout: fixed;
        }

        thead th {
            position: sticky;
            top: 0;
            background: var(--gray-bg);
            z-index: 10;
            text-align: left;
            font-size: 11px;
            color: #555;
            text-transform: uppercase;
            font-weight: 900;
            padding: 6px 12px 8px 12px;
            border-bottom: 2px solid #111;
            vertical-align: bottom;
        }

        .th-filter {
            text-align: center;
        }

        .column-filter {
            width: 145px;
            max-width: 100%;
            height: 32px;
            border-radius: 999px;
            border: 1px solid #d8d8d8;
            background: #fff;
            padding: 0 10px;
            font-weight: 900;
            font-size: 11px;
            outline: none;
            margin-top: 6px;
        }

        tbody tr {
            background: #fff;
            cursor: pointer;
            transition: .16s ease;
        }

        tbody tr:hover {
            background: #f8fbfc;
            transform: translateY(-1px);
        }

        tbody td {
            height: 70px;
            padding: 10px 12px;
            border-top: 2px solid #111;
            border-bottom: 2px solid #111;
            vertical-align: middle;
            font-size: 13px;
        }

        tbody td:first-child {
            border-left: 2px solid #111;
            border-radius: 10px 0 0 10px;
        }

        tbody td:last-child {
            border-right: 2px solid #111;
            border-radius: 0 10px 10px 0;
        }

        .user-main b {
            display: block;
            font-weight: 900;
            font-size: 14px;
            color: #111;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .user-main span,
        .cell-small {
            display: block;
            margin-top: 3px;
            color: #555;
            font-size: 11px;
            font-weight: 700;
        }

        .rut-line {
            font-weight: 900;
            font-size: 14px;
        }

        .copy-icon {
            color: #b5bbc2;
            margin-left: 5px;
            cursor: pointer;
            font-size: 13px;
        }

        .copy-icon:hover {
            color: var(--yellow);
        }

        .copy-icon.copied {
            color: var(--green);
        }

        .pill {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 78px;
            height: 28px;
            border-radius: 6px;
            font-weight: 900;
            font-size: 11px;
            text-transform: uppercase;
        }

        .pill.ok {
            background: var(--cyan);
            color: #fff;
        }

        .pill.lock {
            background: var(--red);
            color: #fff;
        }

        .pill.gray {
            background: #6c757d;
            color: #fff;
        }

        .action-stack {
            display: grid;
            grid-template-columns: 1fr;
            gap: 6px;
        }

        .small-btn {
            height: 30px;
            border-radius: 6px;
            border: 1px solid #d2d2d2;
            background: #fff;
            color: #111;
            font-weight: 900;
            text-transform: uppercase;
            font-size: 11px;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
        }

        .small-btn.edit {
            background: #fff;
        }

        .small-btn.delete {
            background: var(--red);
            border-color: var(--red);
            color: #fff;
        }

        .small-btn.unblock {
            background: #28a745;
            border-color: #28a745;
            color: #fff;
            min-width: 88px;
        }

        .msg-inline {
            margin: 0 0 12px 0;
            padding: 10px 13px;
            border-left: 4px solid #28a745;
            background: #e8f7ee;
            color: #147a35;
            font-size: 12px;
            font-weight: 900;
            border-radius: 9px;
        }

        .modal-center {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,.58);
            z-index: 99999;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .modal-box {
            width: min(460px, 95vw);
            background: #fff;
            border-radius: 18px;
            border-top: 7px solid var(--yellow);
            box-shadow: 0 18px 50px rgba(0,0,0,.35);
            padding: 28px;
            text-align: center;
        }

        .modal-box.danger {
            border-top-color: var(--red);
        }

        .modal-box h2 {
            margin: 0 0 8px 0;
            font-size: 22px;
            font-weight: 900;
        }

        .modal-box p {
            margin: 0 auto 16px auto;
            color: #555;
            max-width: 360px;
            line-height: 1.35;
        }

        .modal-info {
            background: #f5f6f8;
            border: 1px solid #e2e2e2;
            border-radius: 12px;
            padding: 12px;
            font-weight: 900;
            margin-bottom: 18px;
            line-height: 1.3;
        }

        .modal-actions {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
        }

        .modal-actions button,
        .modal-actions a {
            height: 44px;
            border-radius: 9px;
            border: none;
            font-weight: 900;
            text-transform: uppercase;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }

        .modal-cancel {
            background: #111;
            color: #fff;
        }

        .modal-confirm {
            background: var(--yellow);
            color: #111;
        }

        .modal-delete {
            background: var(--red);
            color: #fff;
        }

        @media (max-width: 1250px) {
            .page {
                grid-template-columns: 1fr;
                overflow-y: auto;
            }

            .left-column,
            .right-column {
                height: auto;
                overflow: visible;
            }

            .table-scroll {
                height: 650px;
            }
        }

        @media (max-width: 760px) {
            .page {
                padding: 16px;
            }

            #formUsuario {
                grid-template-columns: 1fr;
            }

            .span-2,
            .section-title,
            .crud-actions,
            .crud-actions .delete-row {
                grid-column: 1;
            }

            .filters-top {
                grid-template-columns: 1fr;
            }

            table {
                min-width: 900px;
            }

            .table-scroll {
                overflow-x: auto;
            }
        }
    
/* =========================================================
   USUARIOS: ELIMINAR SOLO DESDE EL CRUD
   En el listado se deja solo Editar; el eliminar aparece al cargar usuario.
   ========================================================= */
#usuariosTable .action-stack {
    display: flex !important;
    align-items: center !important;
    justify-content: center !important;
}

#usuariosTable .small-btn.edit {
    min-width: 82px !important;
}


/* =========================================================
   USUARIOS: LISTADO MÁS COMPACTO + COPIAR RUT ALINEADO
   Filas más bajas y RUT con icono en la misma línea.
   ========================================================= */

/* Menos separación entre filas */
#usuariosTable {
    border-spacing: 0 6px !important;
}

/* Filas más compactas */
#usuariosTable tbody td {
    height: 52px !important;
    padding: 7px 12px !important;
    vertical-align: middle !important;
}

/* Textos más ordenados */
#usuariosTable .user-main b {
    font-size: 13px !important;
    line-height: 1.15 !important;
}

#usuariosTable .user-main span,
#usuariosTable .cell-small {
    font-size: 10.5px !important;
    margin-top: 2px !important;
    line-height: 1.15 !important;
}

/* RUT + copiar en una sola línea */
#usuariosTable .rut-line {
    display: inline-flex !important;
    align-items: center !important;
    justify-content: flex-start !important;
    gap: 6px !important;
    white-space: nowrap !important;
    font-size: 13px !important;
    line-height: 1 !important;
}

/* Icono copiar del RUT bien alineado */
#usuariosTable .rut-line .copy-icon {
    margin-left: 0 !important;
    position: static !important;
    transform: none !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    width: 14px !important;
    height: 14px !important;
    font-size: 12px !important;
    line-height: 1 !important;
    color: #b5bbc2 !important;
}

/* Hover igual que el estilo que ya usas */
#usuariosTable .rut-line .copy-icon:hover {
    color: #ffc107 !important;
}

/* Botón editar más bajo */
#usuariosTable .small-btn {
    height: 28px !important;
    font-size: 10.5px !important;
}

/* Encabezado un poco más compacto */
#usuariosTable thead th {
    padding-top: 5px !important;
    padding-bottom: 6px !important;
}

/* Estado más compacto */
#usuariosTable .pill {
    height: 25px !important;
    min-width: 72px !important;
    max-width: 150px !important;
    padding: 0 8px !important;
    font-size: 10.2px !important;
    line-height: 1.05 !important;
    text-align: center !important;
    white-space: normal !important;
}


/* Área como listado igual a la web antigua */
#area,
select[name="area"] {
    width: 100%;
    height: 42px;
    border: 1px solid #d0d0d0;
    border-radius: 8px;
    padding: 0 12px;
    background: #fff;
    font-weight: 800;
    color: #111;
    outline: none;
}

#area:focus,
select[name="area"]:focus {
    border-color: #ffc107;
    box-shadow: 0 0 0 2px rgba(255,193,7,.15);
}



/* Validación de MAC / equipo asignado */
.pc-card {
    grid-column: 1 / -1;
    border: 1px solid #ddd;
    border-left: 5px solid var(--cyan);
    background: #f8fdff;
    border-radius: 9px;
    padding: 11px 12px;
    display: none;
    font-size: 12px;
}
.pc-card.warning {
    display: block;
    border-left-color: var(--red);
    background: #fff5f5;
}
.pc-card.ok {
    display: block;
    border-left-color: var(--green);
    background: #f4fff5;
}
.pc-card.info {
    display: block;
    border-left-color: var(--cyan);
}
.pc-card strong { font-size: 13px; }
.pc-card .muted { color: #666; font-size: 11px; margin-top: 3px; }
.pc-card .mini-actions { margin-top: 8px; display: flex; gap: 8px; flex-wrap: wrap; }
.pc-card button {
    height: 30px;
    border: none;
    border-radius: 6px;
    font-size: 11px;
    font-weight: 900;
    cursor: pointer;
    padding: 0 10px;
}
.pc-card .btn-fill { background: var(--cyan); color: #fff; }
.pc-card .btn-clear { background: #111; color: #fff; }


/* =========================================================
   CAMPOS OPCIONALES DESPLEGABLES
   Oculta SAP/remotos/periféricos si están vacíos.
   ========================================================= */
.optional-head {
    grid-column: 1 / -1;
    margin-top: 8px;
    padding: 10px 12px;
    background: #f7f7f7;
    border-left: 4px solid #ffc107;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}
.optional-head strong {
    display: block;
    font-size: 13px;
    font-weight: 900;
    text-transform: uppercase;
}
.optional-head span {
    display: block;
    margin-top: 2px;
    font-size: 11px;
    color: #666;
    font-weight: 700;
}
.btn-more {
    min-height: 34px;
    border: none;
    border-radius: 8px;
    padding: 0 12px;
    background: #111;
    color: #fff;
    font-size: 11px;
    font-weight: 900;
    cursor: pointer;
    text-transform: uppercase;
    white-space: nowrap;
}
.btn-more.open {
    background: #ffc107;
    color: #111;
}
.optional-summary {
    grid-column: 1 / -1;
    display: none;
    gap: 6px;
    flex-wrap: wrap;
    margin-top: 8px;
}
.optional-summary.show {
    display: flex;
}
.optional-summary .chip {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 6px 9px;
    border-radius: 999px;
    background: #eef7ff;
    color: #084c61;
    font-size: 11px;
    font-weight: 900;
}
.optional-fields {
    grid-column: 1 / -1;
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
    margin-top: 10px;
}
.optional-fields.collapsed {
    display: none;
}
@media (max-width: 720px) {
    .optional-head { align-items: flex-start; flex-direction: column; }
    .btn-more { width: 100%; }
    .optional-fields { grid-template-columns: 1fr; }
}


/* =========================================================
   BLOQUE OPCIONAL: CELULAR Y TELÉFONO
   Si está vacío queda oculto y solo aparece botón.
   ========================================================= */
.optional-section-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    background: #f7f7f7;
    border-left: 4px solid #ffc107;
    padding: 12px 14px;
    margin: 18px 0 12px;
}

.optional-section-head .optional-title {
    font-weight: 900;
    text-transform: uppercase;
}

.optional-section-head .optional-sub {
    display: block;
    font-size: 11px;
    color: #555;
    margin-top: 2px;
    text-transform: none;
    font-weight: 700;
}

.optional-toggle {
    border: none;
    background: #111;
    color: #fff;
    border-radius: 8px;
    height: 38px;
    padding: 0 16px;
    font-weight: 900;
    cursor: pointer;
    white-space: nowrap;
    text-transform: uppercase;
}

.optional-toggle:hover {
    background: #000;
}

.optional-content.is-hidden {
    display: none !important;
}


/* =========================================================
   AJUSTES ESTRUCTURA CRUD
   RUT en un solo campo + bloques opcionales sin romper grilla
   ========================================================= */
.rut-unico-group {
    grid-column: 1 / -1;
}

#rut_visible::placeholder {
    color: #777;
    font-weight: 700;
}

#rut_visible {
    letter-spacing: .2px;
}

/* Cuando teléfono se abre, sus campos vuelven a ocupar la grilla normal */
.optional-section-head {
    grid-column: 1 / -1 !important;
}

.optional-content {
    grid-column: 1 / -1;
    display: contents;
}

.optional-content.is-hidden {
    display: none !important;
}

/* Evita que el contenido opcional genere scroll horizontal */
#formUsuario {
    overflow-x: hidden;
}

#area,
select[name="area"] {
    max-width: 100%;
}


/* =========================================================
   BOTONES OPCIONALES IGUALES
   Agregar teléfono y Agregar SAP usan el mismo tamaño/estilo.
   ========================================================= */
.optional-toggle-small,
#toggleTelefonoBtn,
#toggleSapBtn {
    height: 42px !important;
    min-width: 150px !important;
    width: auto !important;
    padding: 0 18px !important;
    border-radius: 8px !important;
    background: #111 !important;
    color: #fff !important;
    border: none !important;
    font-weight: 900 !important;
    font-size: 13px !important;
    line-height: 1 !important;
    text-transform: uppercase !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 6px !important;
    white-space: nowrap !important;
    cursor: pointer !important;
    flex: 0 0 auto !important;
}

.optional-toggle-small:hover,
#toggleTelefonoBtn:hover,
#toggleSapBtn:hover {
    background: #000 !important;
}

/* Evita que el botón de teléfono se estire más que el de SAP */
#telefonoOptionalHead,
#sapOptionalHead {
    grid-column: 1 / -1 !important;
    display: flex !important;
    align-items: center !important;
    justify-content: space-between !important;
    gap: 12px !important;
}

#telefonoOptionalHead .optional-title,
#sapOptionalHead .optional-title {
    max-width: 180px;
}


/* =========================================================
   BOTONES OPCIONALES MISMO TAMAÑO EXACTO
   Teléfono queda del mismo porte que Agregar SAP.
   ========================================================= */
#toggleTelefonoBtn,
#toggleSapBtn {
    width: 130px !important;
    min-width: 130px !important;
    max-width: 130px !important;
    height: 38px !important;
    padding: 0 10px !important;
    border-radius: 8px !important;
    background: #111 !important;
    color: #fff !important;
    border: none !important;
    font-weight: 900 !important;
    font-size: 12px !important;
    line-height: 1 !important;
    text-transform: uppercase !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 5px !important;
    white-space: nowrap !important;
    cursor: pointer !important;
    flex: 0 0 130px !important;
}

#toggleTelefonoBtn:hover,
#toggleSapBtn:hover {
    background: #000 !important;
}


/* =========================================================
   OPCIONALES ESTILO SAP
   Teléfono y PC quedan cerrados si no tienen datos.
   ========================================================= */
#telefonoOptionalHead,
#pcOptionalHead,
#optionalHead {
    grid-column: 1 / -1 !important;
}

#telefonoOptionalContent.optional-fields,
#pcOptionalContent.optional-fields {
    grid-column: 1 / -1 !important;
    display: grid !important;
    grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
    gap: 12px !important;
}

#telefonoOptionalContent.optional-fields.collapsed,
#pcOptionalContent.optional-fields.collapsed,
#bloqueOpcionales.optional-fields.collapsed {
    display: none !important;
}

#toggleTelefonoBtn,
#btnTogglePc,
#btnToggleOptional {
    min-height: 34px !important;
    width: auto !important;
    min-width: 125px !important;
    padding: 0 12px !important;
    border: none !important;
    border-radius: 8px !important;
    background: #111 !important;
    color: #fff !important;
    font-size: 11px !important;
    font-weight: 900 !important;
    cursor: pointer !important;
    text-transform: uppercase !important;
    white-space: nowrap !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 5px !important;
}

#toggleTelefonoBtn.open,
#btnTogglePc.open,
#btnToggleOptional.open {
    background: #ffc107 !important;
    color: #111 !important;
}

@media (max-width: 720px) {
    #telefonoOptionalContent.optional-fields,
    #pcOptionalContent.optional-fields {
        grid-template-columns: 1fr !important;
    }
}



/* =========================================================
   IMPRESORA ASIGNADA EN USUARIOS
   Bloque propio, separado de SAP, para ver rápido HH/IP/serie.
   ========================================================= */
#impresoraOptionalHead {
    grid-column: 1 / -1 !important;
}

#impresoraOptionalContent {
    grid-column: 1 / -1 !important;
    display: grid !important;
    grid-template-columns: 1fr !important;
    gap: 10px !important;
}

#impresoraOptionalContent.collapsed {
    display: none !important;
}

#toggleImpresoraBtn {
    min-height: 34px !important;
    width: auto !important;
    min-width: 135px !important;
    padding: 0 12px !important;
    border: none !important;
    border-radius: 8px !important;
    background: #111 !important;
    color: #fff !important;
    font-size: 11px !important;
    font-weight: 900 !important;
    cursor: pointer !important;
    text-transform: uppercase !important;
    white-space: nowrap !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 5px !important;
}

#toggleImpresoraBtn.open {
    background: #ffc107 !important;
    color: #111 !important;
}

.printer-assigned-card {
    border: 1px solid #e5e5e5;
    border-left: 5px solid #17a2b8;
    background: #f8fdff;
    border-radius: 10px;
    padding: 11px 12px;
    font-size: 12px;
}

.printer-assigned-title {
    font-size: 13px;
    font-weight: 900;
    color: #111;
    margin-bottom: 5px;
}

.printer-assigned-lines {
    color: #555;
    font-size: 11px;
    font-weight: 800;
    line-height: 1.45;
}

.printer-assigned-actions {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    margin-top: 9px;
}

.printer-mini-btn {
    height: 30px;
    border: none;
    border-radius: 7px;
    padding: 0 10px;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 6px;
}

.printer-mini-btn.blue {
    background: #17a2b8;
    color: #fff;
}

.printer-mini-btn.black {
    background: #111;
    color: #fff;
}

#impresora_asig {
    min-height: 74px !important;
    height: 74px !important;
    resize: vertical !important;
    padding-top: 9px !important;
    line-height: 1.25 !important;
}



/* =========================================================
   FIX FINAL: NO MOSTRAR CHIPS AZULES EN SAP / ACCESOS
   Los datos se muestran solo en los campos normales.
   ========================================================= */
#resumenOpcionales,
.optional-summary,
.optional-summary.show,
.optional-summary .chip {
    display: none !important;
    visibility: hidden !important;
    height: 0 !important;
    margin: 0 !important;
    padding: 0 !important;
    overflow: hidden !important;
}





/* =========================================================
   USUARIOS: LISTADO SIN COLUMNA ESTADO
   El correo queda con más espacio y no revienta la fila.
   ========================================================= */
#usuariosTable td:nth-child(5) b {
    display: block !important;
    max-width: 100% !important;
    white-space: normal !important;
    overflow-wrap: anywhere !important;
    word-break: break-word !important;
    line-height: 1.15 !important;
}

#usuariosTable td:nth-child(5) .cell-small {
    max-width: 100% !important;
    white-space: normal !important;
    overflow-wrap: anywhere !important;
}

/* =========================================================
   SIDEBAR GLOBAL
   Esta página usa sidebar.php. No se redefine .sidebar,
   .sidebar-header, .user-card ni .nav-menu aquí para que
   quede igual al index e impresoras.
   ========================================================= */


/* =========================================================
   CRUD SIMPLE: RUT OPCIONAL
   ========================================================= */
.label-note {
    color: #777;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
}

.rut-flex {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 120px;
    gap: 8px;
    align-items: center;
}

.btn-rut-provisorio {
    height: 40px;
    border: none;
    border-radius: 8px;
    background: #111;
    color: #ffc107;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
}

.btn-rut-provisorio:hover {
    background: #000;
    color: #fff;
}

.rut-help {
    display: block;
    margin-top: 6px;
    color: #666;
    font-size: 11px;
    font-weight: 700;
    line-height: 1.25;
}

@media (max-width: 720px) {
    .rut-flex {
        grid-template-columns: 1fr;
    }

    .btn-rut-provisorio {
        width: 100%;
    }
}


/* =========================================================
   MODO LISTADO / REPORTES
   usuarios.php deja de ser el CRUD principal. El CRUD completo vive en mapa.php.
   ========================================================= */
.page {
    grid-template-columns: 1fr !important;
}
.left-column {
    display: none !important;
}
.right-column {
    width: 100% !important;
    height: 100% !important;
}
.user-list-box {
    height: 100% !important;
}
.table-scroll {
    height: calc(100vh - 245px) !important;
}
.small-btn.edit {
    min-width: 110px !important;
    background: #111 !important;
    color: #ffc107 !important;
    border-color: #111 !important;
}
.report-kpis {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 10px;
    margin: 0 0 14px 0;
}
.report-kpi {
    background: #fff;
    border: 1px solid #e2e2e2;
    border-left: 5px solid #ffc107;
    border-radius: 12px;
    padding: 12px 14px;
    box-shadow: 0 3px 10px rgba(0,0,0,.04);
}
.report-kpi b {
    display: block;
    font-size: 22px;
    font-weight: 900;
    color: #111;
}
.report-kpi span {
    display: block;
    margin-top: 3px;
    font-size: 11px;
    font-weight: 900;
    color: #555;
    text-transform: uppercase;
}
@media (max-width: 900px) {
    .report-kpis { grid-template-columns: repeat(2, minmax(0,1fr)); }
}
@media (max-width: 520px) {
    .report-kpis { grid-template-columns: 1fr; }
}



/* =========================================================
   FIX BOTONES BLOQUEADOS: DESBLOQUEAR + MAPA EN UNA LINEA
   ========================================================= */
#usuariosTable th.th-accion,
#usuariosTable td.td-accion {
    min-width: 112px !important;
    width: 112px !important;
}
body.modo-bloqueados #usuariosTable th.th-accion,
body.modo-bloqueados #usuariosTable td.td-accion {
    min-width: 172px !important;
    width: 172px !important;
}
#usuariosTable .action-stack {
    display: flex !important;
    flex-direction: row !important;
    align-items: center !important;
    justify-content: flex-end !important;
    gap: 6px !important;
    width: 100% !important;
    overflow: visible !important;
}
#usuariosTable .small-btn {
    height: 30px !important;
    min-width: auto !important;
    width: auto !important;
    padding: 0 9px !important;
    border-radius: 7px !important;
    font-size: 10px !important;
    line-height: 1 !important;
    white-space: nowrap !important;
    flex: 0 0 auto !important;
}
#usuariosTable .small-btn.unblock {
    min-width: 96px !important;
    background: #28a745 !important;
    border-color: #28a745 !important;
    color: #fff !important;
}
#usuariosTable .small-btn.edit {
    min-width: 58px !important;
    background: #111 !important;
    color: #ffc107 !important;
    border-color: #111 !important;
}
body.modo-bloqueados #usuariosTable td:nth-child(5),
body.modo-bloqueados #usuariosTable th:nth-child(5) {
    width: auto !important;
}


/* =========================================================
   PERMISOS: SOPORTE SOLO LECTURA
   ========================================================= */
body.rol-soporte .page {
    grid-template-columns: minmax(0, 1fr) !important;
}
body.rol-soporte .left-column {
    display: none !important;
}
body.rol-soporte .small-btn.block,
body.rol-soporte .small-btn.unblock,
body.rol-soporte #modalBloquear,
body.rol-soporte #modalGuardar,
body.rol-soporte #modalEliminar,
body.rol-soporte #modalMacDuplicada {
    display: none !important;
}
body.rol-soporte #usuariosTable .action-stack {
    justify-content: center !important;
}
body.rol-soporte #usuariosTable .small-btn.edit {
    min-width: 74px !important;
}

/* =========================================================
   FIX FINAL SCROLL LISTADO USUARIOS
   La tabla toma el espacio restante real y la ultima fila no queda cortada.
   ========================================================= */
body {
    overflow: hidden !important;
}
.main-content {
    height: 100vh !important;
    min-height: 0 !important;
    overflow: hidden !important;
}
.page {
    /* Todo el alto: la barra de 72px de arriba se sacó, el título ahora vive
       dentro del listado. */
    height: 100vh !important;
    min-height: 0 !important;
    overflow: hidden !important;
    align-items: stretch !important;
    padding-bottom: 18px !important;
}
.right-column {
    min-height: 0 !important;
    height: 100% !important;
    overflow: hidden !important;
    display: flex !important;
}
.user-list-box {
    min-height: 0 !important;
    height: 100% !important;
    width: 100% !important;
    display: flex !important;
    flex-direction: column !important;
    overflow: hidden !important;
}
.user-list-box .list-header,
.user-list-box .msg-inline,
.user-list-box .report-kpis,
.user-list-box .filters-top {
    flex: 0 0 auto !important;
}
.table-scroll {
    flex: 1 1 0 !important;
    min-height: 0 !important;
    height: auto !important;
    max-height: none !important;
    overflow-y: auto !important;
    overflow-x: hidden !important;
    padding-right: 8px !important;
    padding-bottom: 18px !important;
    scrollbar-gutter: stable !important;
}
#usuariosTable {
    margin-bottom: 0 !important;
}

/* =========================================================
   LA GRILLA
   Antes cada fila era una tarjeta suelta de 52 px con borde negro de 2 px y
   dos líneas de texto por celda. Acá se pasa a una grilla tipo planilla: una
   línea por celda, líneas finas, y las filas del alto de una línea. Con eso
   entran casi tres veces más usuarios en la misma pantalla.

   Va al final de la hoja a propósito: arriba hay reglas con !important que
   habría que pelear una por una.
   ========================================================= */
#usuariosTable {
    border-collapse: collapse !important;
    border-spacing: 0 !important;
    table-layout: fixed !important;
    width: 100% !important;
    font-size: 12px !important;
}

/* Cabecera fija: al bajar por los 445 usuarios se sigue viendo qué es cada
   columna. Va pegada en el thead y no solo en cada th: con las reglas que ya
   traía la tabla, el sticky por celda no tomaba y la cabecera se iba con el
   scroll. */
#usuariosTable thead {
    position: sticky !important;
    top: 0 !important;
    z-index: 6 !important;
}
#usuariosTable thead th {
    position: sticky !important;
    top: 0 !important;
    z-index: 5 !important;
    background: #111 !important;
    color: #fff !important;
    height: 30px !important;
    padding: 4px 8px !important;
    font-size: 10px !important;
    font-weight: 900 !important;
    text-transform: uppercase !important;
    letter-spacing: .3px !important;
    text-align: left !important;
    border: 1px solid #2b2b2b !important;
    border-radius: 0 !important;
    white-space: nowrap !important;
}

/* Los filtros de Área y Sucursal siguen en su columna. */
#usuariosTable thead th.th-filter { padding-bottom: 4px !important; }
#usuariosTable thead .column-filter {
    display: block !important;
    width: 100% !important;
    height: 20px !important;
    margin-top: 3px !important;
    font-size: 10px !important;
    border-radius: 4px !important;
    border: 1px solid #4b4b4b !important;
    background: #fff !important;
    color: #111 !important;
}

/* Las filas: una línea, sin tarjetas ni bordes gruesos. */
#usuariosTable tbody tr {
    background: #fff !important;
    transform: none !important;
}
#usuariosTable tbody tr:nth-child(even) { background: #fafbfc !important; }
#usuariosTable tbody tr:hover { background: #fff8e1 !important; }

#usuariosTable tbody td {
    height: 26px !important;
    padding: 3px 8px !important;
    border: 1px solid #e3e6ea !important;
    border-radius: 0 !important;
    vertical-align: middle !important;
    font-size: 12px !important;
    font-weight: 700 !important;
    color: #1f2937 !important;
    white-space: nowrap !important;
    overflow: hidden !important;
    text-overflow: ellipsis !important;
    line-height: 1.2 !important;
}
#usuariosTable tbody td b {
    font-weight: 900 !important;
    font-size: 12px !important;
    color: #111 !important;
}

/* Lo que no está no ocupa espacio ni distrae. */
#usuariosTable .vacio { color: #c4cad1 !important; font-weight: 700 !important; }

/* Columnas angostas, en píxeles: en porcentaje el RUT quedaba cortado. */
#usuariosTable thead th.col-num   { width: 40px !important; }
#usuariosTable thead th.col-rut   { width: 110px !important; }

/* Solo el cuerpo: en la cabecera el "#" queda blanco como los otros rótulos. */
#usuariosTable tbody .col-num {
    width: 40px !important;
    text-align: right !important;
    color: #9aa3ad !important;
    font-weight: 700 !important;
    background: #f4f6f8 !important;
}
#usuariosTable tbody tr:hover .col-num { background: #f3e7c0 !important; }
#usuariosTable .col-rut { font-variant-numeric: tabular-nums !important; }
#usuariosTable .col-rut .rut-txt { font-weight: 900 !important; }

#usuariosTable .copy-icon {
    margin-left: 4px !important;
    color: #c4cad1 !important;
    font-size: 10px !important;
    background: none !important;
    width: auto !important;
    height: auto !important;
}
#usuariosTable .copy-icon:hover { color: #f0a800 !important; }
#usuariosTable .icono-extra { margin-left: 5px !important; color: #9aa3ad !important; font-size: 10px !important; }

/* Con filas más bajas cabe más tabla en pantalla. */
.table-scroll { height: calc(100vh - 215px) !important; }

@media(max-width: 1100px) {
    #usuariosTable { font-size: 11px !important; }
    #usuariosTable tbody td { padding: 3px 6px !important; }
}

/* Toda la fila abre al usuario en el maestro, así que se ve que es apretable. */
#usuariosTable tbody tr { cursor: pointer !important; }


/* =========================================================
   LA FICHA DE LA PERSONA (PANEL DE LA DERECHA)
   Entra por el costado, encima del listado, y adentro muestra la ficha de
   mapa.php: datos, teléfono, computador, impresión, correo, remoto, SAP.
   El listado se sigue viendo detrás y apretar otra fila cambia la ficha.
   ========================================================= */
/* Se muestra y se esconde con display, no con transform: en esta hoja hay
   reglas que anulan los transform y el panel quedaba fuera de la pantalla. */
.panel-ficha {
    position: fixed;
    top: 0;
    right: 0;
    height: 100vh;
    width: min(880px, 64vw);
    background: #fff;
    border-left: 1px solid #d9dee6;
    box-shadow: -18px 0 44px rgba(0,0,0,.22);
    z-index: 1500;
    display: none;
    flex-direction: column;
}
.panel-ficha.abierto { display: flex; }

.panel-ficha-head {
    flex: 0 0 auto;
    background: #111;
    border-bottom: 3px solid var(--yellow);
    padding: 14px 18px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
}
.panel-ficha-quien { display: flex; align-items: center; gap: 13px; min-width: 0; }
.panel-ficha-iniciales {
    flex: 0 0 auto;
    width: 46px;
    height: 46px;
    border-radius: 999px;
    background: var(--yellow);
    color: #111;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 16px;
    font-weight: 900;
    letter-spacing: .5px;
}
.panel-ficha-head h2 {
    margin: 0;
    font-size: 18px;
    font-weight: 900;
    color: #fff;
    line-height: 1.15;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.panel-ficha-head #fichaSub {
    display: block;
    margin-top: 3px;
    font-size: 11px;
    font-weight: 800;
    color: #cbd5e1;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
/* "Eliminar usuario" en la cabecera: texto suelto con su nombre escrito, como
   estaba, solo un poco más grande para poder apretarlo bien. */
.ficha-accion-borrar {
    margin-top: 7px;
    background: none;
    border: 0;
    padding: 0;
    color: #ff9b9b;
    font-family: inherit;
    font-size: 13px;
    font-weight: 900;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 7px;
}
.ficha-accion-borrar i { font-size: 13px; }
.ficha-accion-borrar:hover { color: #fff; text-decoration: underline; }

.panel-ficha-cerrar {
    background: none;
    border: 0;
    color: #fff;
    font-size: 30px;
    line-height: 1;
    cursor: pointer;
    opacity: .8;
    padding: 0 4px;
}
.panel-ficha-cerrar:hover { opacity: 1; color: var(--yellow); }

/* La barra de pestañas, con el subrayado del que está abierto como en el panel
   de Microsoft. */
.panel-ficha-pestanas {
    flex: 0 0 auto;
    display: flex;
    gap: 4px;
    padding: 0 18px;
    border-bottom: 1px solid #e5e7eb;
    background: #fff;
    overflow-x: auto;
}
.ficha-pestana {
    border: 0;
    background: none;
    padding: 13px 12px 11px;
    border-bottom: 3px solid transparent;
    color: #5b6675;
    font-family: inherit;
    font-size: 12.5px;
    font-weight: 900;
    cursor: pointer;
    white-space: nowrap;
    display: inline-flex;
    align-items: center;
    gap: 7px;
}
.ficha-pestana:hover { color: #111; }
.ficha-pestana.activa { color: #111; border-bottom-color: var(--yellow); }
.ficha-punto {
    width: 7px;
    height: 7px;
    border-radius: 999px;
    background: var(--yellow);
    display: none;
}
.ficha-pestana.con-datos .ficha-punto { display: inline-block; }

#formFicha { flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column; }
.panel-ficha-cuerpo { flex: 1 1 auto; min-height: 0; position: relative; overflow-y: auto; padding: 18px; }
.ficha-panel { display: none; }
.ficha-panel.abierto { display: block; }

/* Guardar y Cerrar pegados al pie del panel, siempre a la vista. */
.panel-ficha-pie {
    flex: 0 0 auto;
    display: flex;
    gap: 9px;
    padding: 12px 18px;
    border-top: 1px solid #e5e7eb;
    background: #fff;
}
.panel-ficha-pie .btn { height: 42px; padding: 0 22px; font-size: 12px; }

/* Los dos botones del pie: chicos, del ancho de su texto. */
.btn-ficha-guardar,
.btn-ficha-cancelar {
    height: 34px;
    border-radius: 6px;
    padding: 0 16px;
    font-family: inherit;
    font-size: 12.5px;
    font-weight: 800;
    cursor: pointer;
    white-space: nowrap;
}
.btn-ficha-guardar { border: 1px solid #111; background: #111; color: var(--yellow); }
.btn-ficha-guardar:hover { background: var(--yellow); border-color: var(--yellow); color: #111; }
.btn-ficha-cancelar { border: 1px solid #cfd6de; background: #fff; color: #4b5563; }
.btn-ficha-cancelar:hover { background: #f3f5f8; color: #111; }

/* Los campos, editables, con su rótulo arriba. */
.ficha-dato input.form-control,
.ficha-dato select.form-control,
.ficha-dato textarea.form-control {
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
}
.ficha-dato textarea.form-control { height: 66px; padding: 9px 11px; resize: vertical; line-height: 1.35; }
.ficha-dato input.form-control:focus,
.ficha-dato select.form-control:focus,
.ficha-dato textarea.form-control:focus {
    border-color: var(--yellow);
    box-shadow: 0 0 0 3px rgba(255,193,7,.18);
}
.ficha-dato input.form-control[readonly] { background: #f4f6f8; color: #5b6675; }
.ficha-dato .mono-campo { font-family: Consolas, monospace; }

/* Los datos en dos columnas, cada uno con su rótulo arriba: se lee de corrido
   sin tener que adivinar qué es cada cosa. */
.ficha-grupo { margin: 0 0 22px; }
.ficha-grupo-titulo {
    margin: 0 0 12px;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .4px;
    color: #111;
    padding-left: 9px;
    border-left: 4px solid var(--yellow);
}
.ficha-datos {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px 26px;
}
.ficha-dato { min-width: 0; }
.ficha-dato .rotulo {
    display: block;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .3px;
    color: #6b7684;
    margin-bottom: 3px;
}
.ficha-dato .valor {
    display: block;
    font-size: 14px;
    font-weight: 800;
    color: #111;
    word-break: break-word;
    line-height: 1.3;
}
.ficha-dato .valor.mono { font-family: Consolas, monospace; font-size: 13px; }
.ficha-dato .valor.vacio { color: #a9b2bd; font-weight: 700; }
.ficha-dato.ancho { grid-column: 1 / -1; }

/* Aviso de "no tiene nada de esto". */
.ficha-vacio {
    padding: 34px 20px;
    text-align: center;
    color: #6b7684;
    font-size: 13px;
    font-weight: 800;
    background: #f7f9fb;
    border: 1px dashed #d7dde5;
    border-radius: 12px;
}
.ficha-vacio i { display: block; font-size: 22px; color: #c3cbd5; margin-bottom: 9px; }
/* Las compras de la persona: una tarjeta por carpeta. */
.ficha-compra { border: 1px solid #e5e7eb; border-radius: 8px; margin: 0 0 10px; overflow: hidden; }
.ficha-compra-cab { display: flex; align-items: center; gap: 10px; padding: 9px 12px; background: #fafbfc; }
.ficha-compra-cab > i { font-size: 24px; color: #ffc107; }
.ficha-compra-nombre { flex: 1; min-width: 0; display: flex; flex-direction: column; line-height: 1.3; }
.ficha-compra-nombre b { font-size: 12.5px; color: #111; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.ficha-compra-nombre small { font-size: 10.5px; font-weight: 700; color: #5b6675; }
.ficha-compra-abrir { flex: 0 0 auto; font-size: 10px; font-weight: 900; text-transform: uppercase; color: #111; text-decoration: none;
    border: 1px solid #d7dee6; border-radius: 6px; padding: 5px 9px; background: #fff; }
.ficha-compra-abrir:hover { border-color: #ffc107; background: #fffdf3; }
.ficha-compra-docs { list-style: none; margin: 0; padding: 4px 12px 8px; }
.ficha-compra-docs li { padding: 3px 0; border-bottom: 1px solid #f1f3f6; font-size: 12px; }
.ficha-compra-docs li:last-child { border-bottom: 0; }
.ficha-compra-docs a { color: #111; font-weight: 700; text-decoration: none; display: inline-flex; gap: 8px; align-items: center; }
.ficha-compra-docs a:hover { color: #1d4ed8; text-decoration: underline; }
.ficha-compra-docs i { width: 15px; text-align: center; color: #5b6675; }
.ficha-compra-docs i.ico-pdf { color: #b42318; }
.ficha-compra-docs i.ico-xls { color: #147a35; }
.ficha-compra-docs i.ico-doc { color: #1d4ed8; }

/* Las tarjetas de los equipos que tiene la persona. */
.ficha-equipo {
    border: 1px solid #e5e7eb;
    border-radius: 10px;
    padding: 11px 13px;
    margin-bottom: 9px;
    background: #fff;
}
.ficha-equipo.es-de-la-ficha { border-color: var(--yellow); background: #fffdf3; }
.ficha-equipo-top { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
.ficha-equipo-top b { font-size: 13px; font-weight: 900; color: #111; }
.ficha-equipo-etiqueta {
    font-size: 9px;
    font-weight: 900;
    text-transform: uppercase;
    background: var(--yellow);
    color: #111;
    border-radius: 999px;
    padding: 2px 8px;
    white-space: nowrap;
}
.ficha-equipo-detalle { margin-top: 5px; font-size: 11.5px; font-weight: 800; color: #6b7684; }
.ficha-equipo-detalle .mono { font-family: Consolas, monospace; }
.btn-usar-equipo {
    border: 0;
    border-radius: 6px;
    background: #111;
    color: var(--yellow);
    font-size: 9.5px;
    font-weight: 900;
    text-transform: uppercase;
    padding: 4px 10px;
    cursor: pointer;
    white-space: nowrap;
}
.btn-usar-equipo:hover { background: var(--yellow); color: #111; }
.ficha-pista { display: block; margin-top: 5px; font-size: 11px; font-weight: 800; color: #7c8797; line-height: 1.3; }

/* =========================================================
   BUSCADOR DE EQUIPOS PARA ASIGNAR
   Reemplaza al desplegable de 447 líneas. Se escribe el nombre del PC, la MAC o
   la persona que lo tiene, y los que son de alguien salen marcados.
   ========================================================= */
/* =========================================================
   LA PESTAÑA DEL PC, MÁS CORTA
   Son 13 campos y con dos columnas la pestaña quedaba de 700px: había que
   desplazarse para llegar al botón de guardar. Los valores son cortos —i5, 16GB,
   SSD, W11, Sí/No— así que entran de tres en fila y la pestaña se acorta a la
   mitad sin apretar nada.
   ========================================================= */
#fichaPanelPc .ficha-datos { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 11px 18px; }
#fichaPanelPc .ficha-grupo { margin: 0 0 13px; }
#fichaPanelPc .ficha-grupo-titulo { margin: 0 0 8px; }
/* Los campos un poco más bajos: son 13 y así el botón de guardar queda a la vista
   sin desplazarse. */
#fichaPanelPc .ficha-dato input,
#fichaPanelPc .ficha-dato select { height: 38px; }
/* La fila del buscador y "Crear PC nuevo" se mantiene ancha: ahí sí se escribe. */
#fichaPanelPc .ficha-fila-acciones { margin-bottom: 14px; }
/* El aviso de los otros equipos: una línea, sin franja. */
.ficha-otros-equipos {
    margin: 0 0 10px; font-size: 11px; font-weight: 800; color: #8a6500; line-height: 1.35;
}
.ficha-otros-equipos i { margin-right: 5px; color: #c8a200; }
.ficha-otros-equipos b { color: #6b5200; }
@media (max-width: 1200px) {
    #fichaPanelPc .ficha-datos { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}

.busca-equipo { margin-bottom: 13px; }
/* El campo y el botón en una línea y del mismo alto. */
.busca-equipo-fila { display: flex; align-items: stretch; gap: 9px; }
.busca-equipo-campo { position: relative; flex: 1 1 auto; min-width: 0; }
.busca-equipo-campo .form-control { width: 100%; }
.busca-equipo-fila .btn-pc-nuevo { align-self: stretch; height: auto; white-space: nowrap; }
.busca-equipo-lista {
    display: none; position: absolute; left: 0; right: 0; top: calc(100% + 3px);
    max-height: 300px; overflow-y: auto; z-index: 30;
    background: #fff; border: 1px solid #d5dae1; border-radius: 9px;
    box-shadow: 0 14px 34px rgba(0,0,0,.16); padding: 4px;
}
.busca-equipo-lista.abierta { display: block; }
.busca-equipo-titulo {
    padding: 6px 8px 4px; font-size: 9.5px; font-weight: 900; text-transform: uppercase;
    letter-spacing: .4px; color: #6b7684;
}
/* Amarillo oscuro, el mismo que ya usa esta página para llamar la atención. */
.busca-equipo-titulo.ojo { color: #8a6500; }
.busca-equipo-op {
    display: block; width: 100%; text-align: left; border: 0; background: none; cursor: pointer;
    padding: 6px 8px; border-radius: 6px; font-family: inherit;
}
.busca-equipo-op:hover { background: #fff8e1; }
.busca-equipo-op b { display: block; font-size: 12.5px; font-weight: 900; color: #111; }
.busca-equipo-op .mac { font-family: Consolas, monospace; font-size: 10.5px; font-weight: 800; color: #6b7280; }
.busca-equipo-op .libre { display: block; font-size: 10.5px; font-weight: 900; color: #15803d; margin-top: 1px; }
/* El que ya tiene dueño va con la franja naranja y con el nombre de quién lo
   tiene, para no traspasarlo sin darse cuenta. */
.busca-equipo-op.ocupado { box-shadow: inset 3px 0 0 var(--yellow); }
.busca-equipo-op .tiene {
    display: block; font-size: 10.5px; font-weight: 900; color: #8a6500; margin-top: 1px;
}
.busca-equipo-op .tiene i { font-size: 9px; margin-right: 3px; color: #c8a200; }
.busca-equipo-nada { padding: 9px 8px; font-size: 11.5px; font-weight: 800; color: #6b7280; line-height: 1.4; }

/* Los carteles de la pestaña del PC se sacaron: repetían en una franja entera lo
   que ya se ve en los campos, y este estilo quedó sin uso. */

/* La fila con el desplegable del inventario y el botón de PC nuevo. */
.ficha-fila-acciones {
    display: flex;
    align-items: flex-end;
    gap: 10px;
    margin-bottom: 14px;
}
.btn-pc-nuevo {
    flex: 0 0 auto;
    height: 38px;
    border: 1px solid #111;
    border-radius: 8px;
    background: #111;
    color: var(--yellow);
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .3px;
    padding: 0 14px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 7px;
    white-space: nowrap;
}
.btn-pc-nuevo:hover { background: var(--yellow); color: #111; }

/* El RUT: campo y botón de RUT provisorio, igual que en el maestro. */
.ficha-fila-rut { display: flex; gap: 9px; align-items: center; }
.ficha-fila-rut .form-control { flex: 1 1 auto; min-width: 0; }
.rotulo-nota {
    font-size: 9px;
    font-weight: 900;
    color: #b58900;
    background: #fff8e1;
    border-radius: 999px;
    padding: 1px 7px;
    margin-left: 5px;
    text-transform: uppercase;
}
.btn-rut-ficha {
    flex: 0 0 auto;
    height: 38px;
    border: 1px solid #111;
    border-radius: 8px;
    background: #111;
    color: var(--yellow);
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    padding: 0 13px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 7px;
    white-space: nowrap;
}
.btn-rut-ficha:hover { background: var(--yellow); color: #111; }

/*
   EL MAESTRO DE ANEXOS DENTRO DEL PANEL
   Mismo cuadro amarillo del mapa relacional: se busca el anexo y se aprieta.
*/
.anexo-master-box {
    border: 1px solid #ffe08a;
    border-left: 5px solid var(--yellow);
    background: #fffaf0;
    border-radius: 12px;
    padding: 12px;
}
.anexo-master-title {
    display: flex;
    align-items: center;
    gap: 8px;
    color: #6c5700;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    margin-bottom: 8px;
}
.anexo-search-wrap { position: relative; }
.anexo-search-wrap > i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #8b7a3f; }
.anexo-search-input {
    width: 100%;
    height: 40px;
    border: 2px solid var(--yellow);
    border-radius: 10px;
    background: #fff;
    padding: 0 12px 0 36px;
    font-size: 12px;
    font-weight: 900;
    color: #111;
    outline: none;
}
.anexo-master-help { display: block; margin-top: 7px; font-size: 10.5px; font-weight: 800; color: #6c5700; line-height: 1.3; }
.anexo-results {
    display: none;
    margin-top: 9px;
    border: 1px solid #eee;
    border-radius: 12px;
    background: #fff;
    max-height: 235px;
    overflow-y: auto;
    box-shadow: 0 12px 22px rgba(0,0,0,.08);
}
.anexo-results.show { display: block; }
.anexo-item {
    width: 100%;
    border: 0;
    border-bottom: 1px solid #f0f0f0;
    background: #fff;
    text-align: left;
    padding: 10px 12px;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 10px;
    align-items: center;
    font-family: inherit;
}
.anexo-item:last-child { border-bottom: 0; }
.anexo-item.usable { cursor: pointer; }
.anexo-item.usable:hover { background: #fff8df; }
/* Las ocupadas también se pueden apretar: al hacerlo el sistema avisa de quién es
   el anexo y pregunta si se le pasa a esta persona. */
.anexo-item.busy { opacity: .9; cursor: pointer; background: #fafafa; }
.anexo-item.busy:hover { background: #fff1f1; }
.anexo-title { display: block; font-size: 12.5px; font-weight: 900; color: #111; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.anexo-meta { display: block; margin-top: 3px; font-size: 10.8px; font-weight: 800; color: #666; line-height: 1.25; }
.anexo-pill {
    height: 24px;
    border-radius: 999px;
    padding: 0 9px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 9.5px;
    font-weight: 900;
    text-transform: uppercase;
    white-space: nowrap;
    background: #e8f7ee;
    color: #147a35;
}
.anexo-pill.busy { background: #fff3cd; color: #8a6500; }
/* Verde el que se puede usar, rojo el que ya tiene dueño, amarillo el de la
   propia persona. El color se ve también en la fila, para distinguirlas de una. */
.anexo-pill.libre { background: #e8f7ee; color: #147a35; }
.anexo-pill.ocupado { background: #fdecec; color: #b02a2a; }
.anexo-pill.actual { background: var(--yellow); color: #111; }
.anexo-item.busy .anexo-title { color: #8a3b3b; }
.anexo-item.busy .anexo-meta { color: #a86a6a; }
.anexo-empty { padding: 12px; background: #f8f9fa; color: #666; font-size: 12px; font-weight: 900; }

.btn-quitar-anexo {
    height: 36px;
    border: 1px solid #f0c6c6;
    border-radius: 8px;
    background: #fff5f5;
    color: #b02a2a;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    padding: 0 14px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 7px;
}
.btn-quitar-anexo:hover { background: #dc3545; border-color: #dc3545; color: #fff; }

.panel-ficha-cargando {
    position: absolute;
    inset: 0;
    display: none;
    align-items: center;
    justify-content: center;
    gap: 10px;
    background: #f3f5f8;
    color: #64748b;
    font-size: 13px;
    font-weight: 900;
    text-transform: uppercase;
}
.panel-ficha-cargando.visible { display: flex; }

/* La fila que se está viendo en la ficha queda marcada igual que en el maestro. */
@media (max-width: 1100px) {
    .panel-ficha { width: 100vw; }
}


/* =========================================================
   MAESTRO DEL USUARIO
   El formulario queda fijo a la izquierda del listado, igual que el maestro
   de impresoras: se aprieta el lápiz de una fila y el usuario se carga aquí
   al lado, sin cambiar de página.
   ========================================================= */
.page {
    grid-template-columns: 390px minmax(0, 1fr) !important;
}
/* El mismo alto que el listado de al lado. Lo que se desplaza son los campos,
   no la caja: así los botones del pie quedan siempre a la vista. */
.left-column {
    display: block !important;
    height: 100% !important;
    min-height: 0 !important;
    overflow: hidden !important;
    padding-right: 6px !important;
}
#maestroUsuario .box {
    display: flex !important;
    flex-direction: column !important;
    max-height: 100% !important;
    min-height: 0 !important;
}
#maestroUsuario .maestro-head { flex: 0 0 auto; }
#maestroUsuario #formUsuario {
    flex: 1 1 auto;
    min-height: 0;
    overflow-y: auto;
    align-content: start;
    padding-right: 4px;
}
#maestroUsuario .crud-actions { flex: 0 0 auto; }
/*
   El maestro de la izquierda ya no se muestra: todo se edita en la ficha que se
   abre al apretar una fila. El formulario sigue en la página —escondido— porque
   de ahí salen las listas de área, cargo y sucursal que usa la ficha, y el
   borrado. El listado queda con todo el ancho.
*/
.page { grid-template-columns: minmax(0, 1fr) !important; }
.left-column { display: none !important; }

/* El botón para crear una persona nueva, arriba del listado. */
.btn-microsoft-usuarios{height:34px;border:1px solid #f0d68a;border-radius:8px;background:#fffdf3;color:#7a5a00;font-size:11px;font-weight:900;text-transform:uppercase;letter-spacing:.3px;padding:0 13px;display:inline-flex;align-items:center;gap:7px;text-decoration:none;white-space:nowrap}
.btn-microsoft-usuarios:hover{background:#ffc107;color:#111;border-color:#ffc107}
.btn-nuevo-usuario {
    flex: 0 0 auto;
    height: 36px;
    border: 1px solid #111;
    border-radius: 8px;
    background: #111;
    color: var(--yellow);
    font-family: inherit;
    font-size: 11.5px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .3px;
    padding: 0 15px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    white-space: nowrap;
}
.btn-nuevo-usuario:hover { background: var(--yellow); color: #111; }

/* La única línea de título: nombre a la izquierda, botones a la derecha. */
.list-header { display: flex; align-items: center; justify-content: space-between; gap: 14px; flex-wrap: wrap; }
.list-header-acciones { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.grupo-vista {
    height: 38px;
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 4px;
    border: 1px solid #e5e7eb;
    border-radius: 999px;
    background: #f8f9fa;
}
.grupo-rotulo {
    padding: 0 5px 0 9px;
    font-size: 10px;
    font-weight: 900;
    text-transform: uppercase;
    color: #777;
    letter-spacing: .3px;
}
.pastilla-vista,
.pastilla-excel {
    height: 30px;
    padding: 0 11px;
    border-radius: 999px;
    display: inline-flex;
    align-items: center;
    gap: 7px;
    text-decoration: none;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    white-space: nowrap;
    border: 1px solid #d7d7d7;
    background: #fff;
    color: #111;
}
.pastilla-vista b {
    min-width: 22px;
    height: 20px;
    padding: 0 6px;
    border-radius: 999px;
    background: #111;
    color: var(--yellow);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 11px;
}
.pastilla-vista.activa { background: #111; color: var(--yellow); border-color: var(--yellow); }
.pastilla-vista.activa b { background: var(--yellow); color: #111; }
.pastilla-vista.bloqueada { border-color: #f0b6bf; color: #dc3545; }
.pastilla-vista.bloqueada.activa { background: #dc3545; color: #fff; border-color: #dc3545; }
.pastilla-vista.bloqueada.activa b { background: #fff; color: #dc3545; }
.pastilla-excel { border-color: #b7e0c2; color: #198754; }
.pastilla-excel:hover { background: #198754; color: #fff; }

#maestroUsuario .box {
    padding: 16px !important;
    border-top-width: 5px !important;
}

.maestro-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 10px;
    margin-bottom: 14px;
    padding-bottom: 10px;
    border-bottom: 2px solid #eee;
}
.maestro-head h2 {
    margin: 0 !important;
    border: 0 !important;
    padding: 0 !important;
    font-size: 15px !important;
    font-weight: 900;
    text-transform: uppercase;
    color: #111;
    display: flex;
    align-items: center;
    gap: 8px;
}
.maestro-head .maestro-sub {
    display: block;
    margin-top: 4px;
    font-size: 11px;
    font-weight: 800;
    color: #666;
    line-height: 1.3;
}
/* Botón para empezar un usuario nuevo, al lado del título. */
.btn-maestro-nuevo {
    flex: 0 0 auto;
    border: 0;
    border-radius: 7px;
    background: var(--yellow);
    color: #111;
    padding: 7px 12px;
    font-size: 11px;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: .3px;
    cursor: pointer;
    white-space: nowrap;
}
.btn-maestro-nuevo:hover { background: #e0a800; }

/* A 390px de ancho los campos van más juntos y más bajos. */
#maestroUsuario #formUsuario { gap: 9px 10px !important; }
#maestroUsuario #formUsuario .form-group { margin-bottom: 0 !important; }
#maestroUsuario #formUsuario .form-control {
    height: 38px !important;
    font-size: 13px !important;
}
#maestroUsuario #formUsuario textarea.form-control { height: auto !important; }
#maestroUsuario .section-title { font-size: 11px !important; padding: 7px 9px !important; }
#maestroUsuario .rut-help { font-size: 10px !important; line-height: 1.25 !important; }

/* El aviso de "aquí puedes dejar guardado el correo" se saca: en una columna
   angosta se lleva el espacio que necesitan los campos. */
#maestroUsuario #formUsuario .form-group:has(.correo-help-box) {
    display: none !important;
}

/* Los tres botones en una sola línea, repartiéndose el ancho. Van con flex y no
   con grid a propósito: así, cuando Eliminar está oculto porque no hay usuario
   cargado, los otros dos ocupan todo y no queda un hueco. */
#maestroUsuario .crud-actions {
    display: flex !important;
    flex-wrap: nowrap !important;
    align-items: center !important;
    gap: 7px !important;
    border-top: 1px solid #e5e7eb;
    padding-top: 12px;
    margin-top: 4px !important;
}
#maestroUsuario .crud-actions .btn,
#maestroUsuario .crud-actions .delete-row {
    flex: 1 1 0 !important;
    min-width: 0 !important;
    width: auto !important;
    grid-column: auto !important;
    margin: 0 !important;
    height: 40px !important;
    padding: 0 6px !important;
    font-size: 11px !important;
    letter-spacing: 0 !important;
    white-space: nowrap !important;
    overflow: hidden !important;
    gap: 6px !important;
}
/* En la columna más angosta el texto solo, sin los iconos, para que no se corte. */
@media (max-width: 1220px) {
    #maestroUsuario .crud-actions .btn i { display: none !important; }
}

/* El resumen queda debajo del maestro, como el panel lateral de impresoras. */

/* La fila que se está editando queda marcada en el listado. */
#usuariosTable tbody tr.fila-en-maestro td {
    background: #fff8e1 !important;
    box-shadow: inset 0 0 0 1px #ffc107;
}

/*
   En pantallas chicas el listado igual ocupa todo el ancho: la página quedó
   en una sola columna cuando se escondió el maestro de la izquierda.

   Acá antes se volvía a partir en dos y se le reservaban 340px a esa columna
   que ya no existe, así que el listado se apretaba contra el borde y al lado
   quedaba media pantalla en blanco. En un notebook de 14" saltaba apenas se
   agrandaba la letra: a 1280 de ancho la tabla tenía 340px para 880 que
   necesita. Esas dos líneas se sacaron; la página se queda con la regla de
   una sola columna que está más arriba.

   Lo que sí hace falta acá es que la tabla no se comprima hasta quedar
   ilegible: mantiene su ancho mínimo y se corre de lado dentro de su caja,
   sin mover la página entera.
*/
@media (max-width: 1500px) {
    #usuariosTable { min-width: 880px !important; }
    .table-scroll { overflow-x: auto !important; }
}

</style>
<!-- VERSION MODIFICADA: sin botón Nuevo usuario en barra superior; alta se realiza en registro_nuevo_usuarios.php -->
</head>

<body class="<?= $modo_listado === 'bloqueados' ? 'modo-bloqueados' : 'modo-activos' ?> <?= $puedeEditarUsuarios ? 'rol-admin' : 'rol-soporte' ?>">
<?php include 'sidebar.php'; ?>

<div class="main-content">

        <section class="page">
            <?php if ($puedeEditarUsuarios): ?>
            <?php /* El maestro del usuario: el mismo formulario de siempre, fijo a la
                     izquierda del listado, igual que el maestro de impresoras. El lápiz
                     de cada fila carga al usuario aquí. */ ?>
            <div class="left-column" id="maestroUsuario">
                <div class="box">
                    <div class="maestro-head">
                        <div>
                            <h2><i class="fas fa-user-pen"></i> Maestro del usuario</h2>
                            <span class="maestro-sub" id="maestroSub">Aprieta una fila del listado para cargarla acá.</span>
                        </div>
                        <button type="button" class="btn-maestro-nuevo" onclick="nuevoUsuarioMaestro()" title="Dejar el formulario en blanco para cargar un usuario nuevo">
                            <i class="fas fa-plus"></i> Nuevo
                        </button>
                    </div>

                    <form action="usuarios.php" method="POST" id="formUsuario" onsubmit="return confirmarGuardar(event)">
                        <input type="hidden" name="rut_original" id="rut_original">
                        <input type="hidden" name="forzar_reasignar_mac" id="forzar_reasignar_mac" value="0">
                        <input type="hidden" name="ver" value="<?= h($modo_listado) ?>">

                        <div class="section-title">Datos del usuario</div>

                        
                        <div class="form-group span-2 rut-unico-group">
                            <label>RUT <small class="label-note">opcional</small></label>
                            <div class="rut-flex">
                                <input type="text"
                                       class="form-control"
                                       id="rut_visible"
                                       placeholder="Ej: 11.111.111-1 o déjalo vacío"
                                       autocomplete="off"
                                       inputmode="text">
                                <button type="button" class="btn-rut-provisorio" onclick="generarRutProvisorioCliente()">
                                    <i class="fas fa-wand-magic-sparkles"></i> Sin RUT
                                </button>
                            </div>
                            <small class="rut-help">Si no tienes RUT, puedes dejarlo vacío o usar un RUT provisorio. Igual se guardará en la base.</small>
                            <input type="hidden" name="rut" id="rut">
                            <input type="hidden" name="dv" id="dv">
                        </div>

                        <div class="form-group span-2">
                            <label>Nombre completo</label>
                            <input type="text" class="form-control" name="nombre" id="nombre" required>
                        </div>

                        <div class="form-group">
                            <label>Área</label>
                            <select class="form-control" name="area" id="area">
                                <option value="">— Seleccionar —</option>
                                <?php foreach ($areas_opciones as $areaOpt): ?>
                                    <option value="<?= h($areaOpt) ?>"><?= h($areaOpt) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label>Cargo / perfil</label>
                            <select class="form-control" name="cargo" id="cargo">
                                <option value="">— Seleccionar —</option>
                                <?php foreach ($cargos_opciones as $c): ?>
                                    <option value="<?= h($c) ?>"><?= h($c) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label>Sucursal</label>
                            <select class="form-control" name="sucursal" id="sucursal">
                                <option value="">— Seleccionar —</option>
                                <?php foreach ($sucursales_opciones as $s): ?>
                                    <option value="<?= h($s) ?>"><?= h($s) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label>Bloqueado</label>
                            <select class="form-control" name="bloqueado" id="bloqueado">
                                <option value="No">No</option>
                                <option value="Si">Sí</option>
                            </select>
                        </div>

                        <div class="section-title">Datos del correo</div>

                        <div class="form-group span-2">
                            <label>Correo electrónico</label>
                            <input type="email" class="form-control" name="correo" id="correo">
                        </div>

                        <div class="form-group span-2">
                            <label>Pass correo</label>
                            <input type="text" class="form-control" name="pass_correo" id="pass_correo" placeholder="Clave/código del correo para guardar credenciales">
                        </div>

                        <div class="form-group span-2">
                            <div class="correo-help-box">
                                <i class="fas fa-envelope-circle-check"></i>
                                <span>Al crear un usuario puedes dejar guardado el correo y su credencial aquí mismo.</span>
                            </div>
                        </div>

                        <!--
                            Campos ocultos para conservar la información técnica existente.
                            El CRUD visible queda simple: Datos del usuario + Datos del correo.
                            Si se carga un usuario desde el listado, estos campos se rellenan por JS
                            y se guardan sin borrar PC, impresora, remoto, SAP ni periféricos.
                        -->
                        <div class="hidden-technical-fields" style="display:none;">
                            <input type="hidden" name="sexo" id="sexo">
                            <input type="hidden" name="fecha_ingreso" id="fecha_ingreso">
                            <input type="hidden" name="f_desvinculado" id="f_desvinculado">
                            <input type="hidden" name="impresora_asig" id="impresora_asig">
                            <input type="hidden" name="celular" id="celular">
                            <input type="hidden" name="modelo_celular" id="modelo_celular">
                            <input type="hidden" name="fecha_entrega_celular" id="fecha_entrega_celular">
                            <input type="hidden" name="numero_fijo" id="numero_fijo">
                            <input type="hidden" name="anexo" id="anexo">
                            <input type="hidden" name="modelo_telefono_fijo" id="modelo_telefono_fijo">
                            <input type="hidden" name="mac_asig" id="mac_asig">
                            <input type="hidden" name="nombre_equipo" id="nombre_equipo">
                            <input type="hidden" name="windows" id="windows">
                            <input type="hidden" name="tipo_equipo" id="tipo_equipo">
                            <input type="hidden" name="procesador" id="procesador">
                            <input type="hidden" name="memoria" id="memoria">
                            <input type="hidden" name="monitor" id="monitor">
                            <input type="hidden" name="tarjeta_wifi" id="tarjeta_wifi">
                            <input type="hidden" name="usuario_remoto" id="usuario_remoto">
                            <input type="hidden" name="servidor" id="servidor">
                            <input type="hidden" name="ip_remoto" id="ip_remoto">
                            <input type="hidden" name="compartido" id="compartido">
                            <input type="hidden" name="clave_remoto" id="clave_remoto">
                            <input type="hidden" name="usuario_sap" id="usuario_sap">
                            <input type="hidden" name="licencia_sap" id="licencia_sap">
                            <?php /* Los cuatro que antes solo se editaban en el mapa: van acá
                                     escondidos para que guardar desde el maestro no los borre. */ ?>
                            <input type="hidden" name="mac_celular" id="mac_celular">
                            <input type="hidden" name="clave_sap" id="clave_sap">
                            <input type="hidden" name="cotizador" id="cotizador">
                            <input type="hidden" name="clave_cotizador" id="clave_cotizador">
                            <select id="selector_remoto_libre_usuario" style="display:none;"><option value=""></option></select>
                            <div id="remotoLibrePreviewUsuario"></div>
                            <div id="pcAsignadoInfo" class="pc-card"></div>
                            <div id="resumenOpcionales"></div>
                            <div id="impresoraAsignadaPreview" style="display:none;"></div>
                            <div id="impresoraAsignadaPreviewText"></div>
                            <button type="button" id="btnAbrirIpImpresora" style="display:none;"></button>
                        </div>

                    </form>

                    <?php /* Los botones van fuera del formulario, pegados al pie del
                             maestro: si los campos no alcanzan en la pantalla, se
                             desplazan ellos y Guardar nunca queda escondido. El submit
                             manda el formulario por su atributo form=. */ ?>
                    <div class="crud-actions">
                        <button type="submit" form="formUsuario" class="btn btn-save"><i class="fas fa-save"></i> Guardar</button>
                        <button type="button" class="btn btn-clear" onclick="limpiarFormulario()">Limpiar</button>
                        <button type="button" id="btnEliminarForm" class="btn btn-delete delete-row" onclick="confirmarEliminarDesdeForm()">
                            <i class="fas fa-trash"></i> Eliminar
                        </button>
                    </div>
                </div>

            </div>
            <?php endif; ?>

            <div class="right-column">
                <div class="user-list-box">
                    <?php /* Un solo título arriba. Antes había dos: la barra de la página
                             decía "Listado de Usuarios" y acá abajo se repetía "Listado
                             general de usuarios". Los botones de vista y de Excel se
                             pasaron a esta misma línea. */ ?>
                    <div class="list-header">
                        <div>
                            <h2><?= $modo_listado === 'bloqueados' ? 'Usuarios bloqueados' : 'Listado de Usuarios' ?></h2>
                            <p><?= $puedeEditarUsuarios
                                    ? 'Aprieta una fila y se abre la ficha de esa persona para verla y modificarla.'
                                    : 'Vista de consulta. Aprieta una fila para ver la ficha del usuario en el mapa relacional.' ?></p>
                        </div>

                        <div class="list-header-acciones">
                            <div class="grupo-vista">
                                <span class="grupo-rotulo">Vista</span>
                                <a href="usuarios.php?ver=activos" class="pastilla-vista <?= $modo_listado === 'activos' ? 'activa' : '' ?>">
                                    Activos <b><?= h($total_activos_global) ?></b>
                                </a>
                                <a href="usuarios.php?ver=bloqueados" class="pastilla-vista bloqueada <?= $modo_listado === 'bloqueados' ? 'activa' : '' ?>">
                                    Bloqueados <b><?= h($total_bloqueados_global) ?></b>
                                </a>
                            </div>

                            <div class="grupo-vista">
                                <span class="grupo-rotulo">Excel</span>
                                <a href="usuarios.php?exportar_activos_excel=1" class="pastilla-excel">Activos</a>
                                <a href="usuarios.php?exportar_bloqueados_excel=1" class="pastilla-excel">Bloqueados</a>
                                <a href="usuarios.php?exportar_activos_sin_pc_excel=1" class="pastilla-excel">Sin PC</a>
                            </div>

                            <?php if ($puedeEditarUsuarios): ?>
                                <?php /* Dejar cargo, área, sucursal y bajas igual que en Microsoft 365. */ ?>
                                <a href="usuarios_microsoft.php" class="btn-microsoft-usuarios" title="Subir la exportación de usuarios de Microsoft para dejar cargo, área, sucursal y bajas al día">
                                    <i class="fab fa-microsoft"></i> Actualizar desde Microsoft
                                </a>
                            <?php endif; ?>
                            <?php if ($puedeEditarUsuarios): ?>
                                <?php /* Crear una persona nueva: abre la ficha en blanco. Antes esto
                                         era el "+ Nuevo" del maestro de la izquierda, que ya no se
                                         muestra porque todo se edita en la ficha. */ ?>
                                <button type="button" class="btn-nuevo-usuario" onclick="nuevaFichaUsuario()">
                                    <i class="fas fa-user-plus"></i> Nuevo usuario
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if (isset($_GET['msg']) && trim((string)$_GET['msg']) !== ''): ?>
                        <div class="msg-inline"><i class="fas fa-check-circle"></i> <?= h($_GET['msg']) ?></div>
                    <?php endif; ?>

                    <div class="filters-top">
                        <div class="search-wrap">
                            <i class="fas fa-search"></i>
                            <input type="text" id="globalSearch" placeholder="Filtrar por nombre, RUT, correo, equipo, área o sucursal..." oninput="filterUsers()">
                        </div>

                        <button type="button" class="btn-reset" onclick="limpiarFiltros()">
                            <i class="fas fa-eraser"></i> Limpiar filtros
                        </button>
                    </div>

                    <div class="table-scroll">
                        <table id="usuariosTable">
                            <thead>
                                <tr>
                                    <?php /* Los anchos suman 100% para que la columna de acciones no se
                                             quede con el espacio sobrante, que era lo que apretaba el RUT. */ ?>
                                    <?php /* Las tres angostas van en píxeles desde el CSS: en porcentaje
                                             el RUT quedaba cortado y Acción se llevaba el sobrante. */ ?>
                                    <th class="col-num">#</th>
                                    <th style="width: 21%;">Nombre</th>
                                    <th style="width: 14%;">Cargo</th>
                                    <?php /* Sin columna RUT: muchos son provisorios (99xxxxxxx). Se ve en la
                                             ficha y se sigue pudiendo buscar por él. */ ?>
                                    <th class="th-filter" style="width: 13%;">
                                        Área
                                        <select id="filterArea" class="column-filter" onchange="filterUsers()" onclick="event.stopPropagation()">
                                            <option value="">Todas</option>
                                            <?php foreach($areas_unicas as $a): ?>
                                                <option value="<?= h($a) ?>"><?= h($a) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </th>
                                    <th class="th-filter" style="width: 13%;">
                                        Sucursal
                                        <select id="filterSucursal" class="column-filter" onchange="filterUsers()" onclick="event.stopPropagation()">
                                            <option value="">Todas</option>
                                            <?php foreach($sucursales_opciones as $s): ?>
                                                <option value="<?= h($s) ?>"><?= h($s) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </th>
                                    <th style="width: 24%;">Correo</th>
                                    <th style="width: 15%;">Equipo</th>
                                    <?php /* No hay columna de acciones: bloquear y desbloquear se
                                             manejan desde el maestro, con el campo Bloqueado. */ ?>
                                </tr>
                            </thead>

                            <tbody>
                                <?php $filaNum = 0; ?>
                                <?php foreach($usuarios as $u):
                                    $filaNum++;
                                    $rut = trim((string)($u['rut'] ?? ''));
                                    $dv = trim((string)($u['dv'] ?? ''));
                                    $rut_completo = $rut . ($dv !== '' ? '-' . $dv : '');
                                    $nombre = trim((string)($u['nombre'] ?? ''));
                                    $cargo = trim((string)($u['cargo'] ?? ''));
                                    $area = trim((string)($u['area'] ?? ''));
                                    $sucursal = trim((string)($u['sucursal'] ?? ''));
                                    $correo = trim((string)($u['correo'] ?? ''));
                                    $equipo = trim((string)($u['nombre_equipo'] ?? ''));
                                    $mac = trim((string)($u['mac_asig'] ?? ''));
                                    $sin_pc = ($equipo === '' && $mac === '');
                                    $sin_correo = ($correo === '');
                                    $estado_data = 'activo';
                                    if ($sin_pc) $estado_data .= ' sin_pc';
                                    if ($sin_correo) $estado_data .= ' sin_correo';
                                ?>
                                <tr
                                    data-rut="<?= h($rut) ?>"
                                    data-search="<?= h(strtolower($nombre . ' ' . $rut_completo . ' ' . $correo . ' ' . $equipo . ' ' . $mac . ' ' . ($u['impresora_asig'] ?? '') . ' ' . ($u['ip_remoto'] ?? '') . ' ' . $area . ' ' . $sucursal . ' ' . $cargo)) ?>"
                                    data-area="<?= h(strtolower($area)) ?>"
                                    data-sucursal="<?= h(strtolower($sucursal)) ?>"
                                    data-estado="<?= h($estado_data) ?>"
                                    <?php /* La fila entera carga al usuario en el maestro de la izquierda. */ ?>
                                    onclick="filaClic('<?= h($rut) ?>')"
                                >
                                    <?php
                                        /* Una celda, un dato: la grilla no crece hacia abajo. Lo que no
                                           hay se muestra en gris tenue en vez de "Sin ...". */
                                        $impresora = trim((string)($u['impresora_asig'] ?? ''));
                                        $equipoTexto = $equipo !== '' ? $equipo : $mac;
                                    ?>
                                    <td class="col-num"><?= (int)$filaNum ?></td>

                                    <td title="<?= h($nombre) ?>"><b><?= h($nombre ?: '—') ?></b></td>

                                    <td title="<?= h($cargo) ?>"><?= $cargo !== '' ? h($cargo) : '<span class="vacio">—</span>' ?></td>


                                    <td title="<?= h($area) ?>"><?= $area !== '' ? h($area) : '<span class="vacio">—</span>' ?></td>

                                    <td title="<?= h($sucursal) ?>"><?= $sucursal !== '' ? h($sucursal) : '<span class="vacio">—</span>' ?></td>

                                    <td title="<?= h($correo) ?>"><?= $correo !== '' ? h($correo) : '<span class="vacio">—</span>' ?></td>

                                    <td title="<?= h($equipoTexto !== '' ? $equipoTexto : '') ?><?= $impresora !== '' ? ' · Impresora: ' . h($impresora) : '' ?>">
                                        <?= $equipoTexto !== '' ? h($equipoTexto) : '<span class="vacio">—</span>' ?>
                                        <?php if ($impresora !== ''): ?>
                                            <i class="fas fa-print icono-extra" title="<?= h($impresora) ?>"></i>
                                        <?php endif; ?>
                                    </td>

                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </section>
</div>


<!-- MODAL BLOQUEAR USUARIO -->
<div id="modalBloquear" class="modal-center">
    <div class="modal-box danger">
        <div class="modal-icon-danger"><i class="fas fa-user-lock"></i></div>
        <h2>¿Bloquear usuario?</h2>
        <p class="modal-warning-text">
            El usuario dejará de aparecer en el listado de activos, pero quedará disponible en la vista de bloqueados.
        </p>
        <div class="modal-info" id="bloquearInfo">Usuario seleccionado</div>
        <div class="modal-actions">
            <button type="button" class="modal-cancel" onclick="cerrarModalBloquear()">Cancelar</button>
            <button type="button" class="modal-delete" onclick="confirmarBloqueoUsuario()">Sí, bloquear</button>
        </div>
    </div>
</div>

<!-- MODAL GUARDAR -->
<div id="modalGuardar" class="modal-center">
    <div class="modal-box">
        <h2>¿Guardar cambios?</h2>
        <p>Revisa bien los datos antes de guardar en la ficha del usuario.</p>
        <div class="modal-info" id="guardarInfo">Usuario seleccionado</div>
        <div class="modal-actions">
            <button type="button" class="modal-cancel" onclick="cerrarGuardar()">Cancelar</button>
            <button type="button" class="modal-confirm" onclick="guardarConfirmado()">
                <i class="fas fa-check"></i> Sí, guardar
            </button>
        </div>
    </div>
</div>

<!-- MODAL ELIMINAR -->
<div id="modalEliminar" class="modal-center">
    <div class="modal-box danger">
        <h2>¿Eliminar usuario?</h2>
        <p>Esta acción eliminará el registro desde la tabla usuarios.</p>
        <div class="modal-info" id="eliminarInfo">Usuario seleccionado</div>
        <div class="modal-actions">
            <button type="button" class="modal-cancel" onclick="cerrarEliminar()">Cancelar</button>
            <a href="#" id="linkEliminar" class="modal-delete">
                <i class="fas fa-trash"></i> Sí, eliminar
            </a>
        </div>
    </div>
</div>



<!-- MODAL CONFLICTO MAC -->
<div id="modalMacDuplicada" class="modal-center">
    <div class="modal-box danger">
        <h2>MAC ya asignada</h2>
        <p>Esta MAC ya está vinculada a otro usuario. Para asignarla aquí, primero se desvinculará del usuario anterior.</p>
        <div class="modal-info" id="macDuplicadaInfo">Equipo seleccionado</div>
        <div class="modal-actions">
            <button type="button" class="modal-cancel" onclick="cerrarMacDuplicada()">Cancelar</button>
            <button type="button" class="modal-confirm" onclick="desvincularYGuardar()">
                <i class="fas fa-random"></i> Desvincular y asignar aquí
            </button>
        </div>
    </div>
</div>

<?php /*
   LA FICHA DE LA PERSONA
   Se aprieta una fila y entra este panel por la derecha con todo lo que la
   persona tiene asociado, separado en pestañas: sus datos, el computador, la
   impresora, el anexo y el remoto. Los datos vienen del mismo endpoint que
   alimenta el maestro (?action=ficha_usuario), así que no hay consultas nuevas
   ni datos duplicados.
*/ ?>
<aside id="panelFicha" class="panel-ficha" aria-hidden="true">
    <div class="panel-ficha-head">
        <div class="panel-ficha-quien">
            <span class="panel-ficha-iniciales" id="fichaIniciales">··</span>
            <div>
                <h2 id="fichaNombre">Ficha del usuario</h2>
                <span id="fichaSub"></span>
                <?php if ($puedeEditarUsuarios): ?>
                    <?php /* Borrar la persona. Antes era el botón Eliminar del maestro
                             de la izquierda, que ya no se muestra. */ ?>
                    <button type="button" class="ficha-accion-borrar" onclick="eliminarDesdeLaFicha()">
                        <i class="fas fa-user-minus"></i> Eliminar usuario
                    </button>
                <?php endif; ?>
            </div>
        </div>
        <button type="button" class="panel-ficha-cerrar" onclick="cerrarFichaUsuario()" title="Cerrar la ficha (Esc)">&times;</button>
    </div>

    <?php /* Las pestañas llevan su nombre escrito, y un punto amarillo cuando la
             persona tiene datos ahí, para saberlo sin entrar a mirar. */ ?>
    <div class="panel-ficha-pestanas" id="fichaPestanas">
        <button type="button" class="ficha-pestana activa" data-tab="usuario" onclick="abrirPestanaFicha('usuario')">Usuario</button>
        <button type="button" class="ficha-pestana" data-tab="pc" onclick="abrirPestanaFicha('pc')">Equipo / PC <span class="ficha-punto"></span></button>
        <button type="button" class="ficha-pestana" data-tab="impresora" onclick="abrirPestanaFicha('impresora')">Impresora <span class="ficha-punto"></span></button>
        <button type="button" class="ficha-pestana" data-tab="anexo" onclick="abrirPestanaFicha('anexo')">Anexo <span class="ficha-punto"></span></button>
        <button type="button" class="ficha-pestana" data-tab="remoto" onclick="abrirPestanaFicha('remoto')">Remoto <span class="ficha-punto"></span></button>
        <button type="button" class="ficha-pestana" data-tab="compras" onclick="abrirPestanaFicha('compras')">Compras <span class="ficha-punto"></span></button>
    </div>

    <?php /* Todo lo de la ficha se edita acá mismo. Es un formulario aparte del
             maestro, con los mismos nombres de campo, así que guarda por el mismo
             camino de siempre. Los id van con "f_" para no repetir los del
             maestro. */ ?>
    <form action="usuarios.php" method="POST" id="formFicha" onsubmit="return confirmarGuardarFicha(event)">
        <input type="hidden" name="rut_original" id="f_rut_original">
        <input type="hidden" name="rut" id="f_rut">
        <input type="hidden" name="dv" id="f_dv">
        <input type="hidden" name="ver" value="<?= h($modo_listado) ?>">
        <input type="hidden" name="forzar_reasignar_mac" id="f_forzar_reasignar_mac" value="0">

        <div class="panel-ficha-cuerpo">
            <div class="panel-ficha-cargando" id="fichaCargando"><i class="fas fa-spinner fa-spin"></i> Cargando la ficha…</div>
            <div class="ficha-panel abierto" data-panel="usuario" id="fichaPanelUsuario"></div>
            <div class="ficha-panel" data-panel="pc" id="fichaPanelPc"></div>
            <div class="ficha-panel" data-panel="impresora" id="fichaPanelImpresora"></div>
            <div class="ficha-panel" data-panel="anexo" id="fichaPanelAnexo"></div>
            <div class="ficha-panel" data-panel="remoto" id="fichaPanelRemoto"></div>
            <?php /* Solo para mirar: no lleva campos, así que no viaja al guardar. */ ?>
            <div class="ficha-panel" data-panel="compras" id="fichaPanelCompras"></div>
        </div>

        <?php /* Botones chicos al pie, como el panel de administración de Microsoft:
                 se guarda o se cancela, y dicen qué hacen. */ ?>
        <div class="panel-ficha-pie">
            <button type="submit" class="btn-ficha-guardar">Guardar cambios</button>
            <button type="button" class="btn-ficha-cancelar" onclick="cerrarFichaUsuario()">Cancelar cambios</button>
        </div>
    </form>
</aside>

<script>
    let submitPermitido = false;
    /* Cuál de los dos formularios pidió guardar: el maestro o la ficha. */
    let formularioPendiente = 'maestro';
    let rutEliminarActual = '';
    const puedeEditarUsuarios = <?= $puedeEditarUsuarios ? 'true' : 'false' ?>;

    const campos = <?= json_encode($campos_usuario, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

    const equiposPorMac = <?= json_encode($equipos_disponibles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const anexosMaestro = <?= json_encode($anexos_maestro_lista, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const remotosMaestro = <?= json_encode($remotos_maestro_lista, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const impresorasMaestro = <?= json_encode($impresoras_maestro_lista, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    let conflictoMacActual = null;

    const camposOpcionales = [
        'monitor',
        'tarjeta_wifi',
        'usuario_remoto',
        'servidor',
        'ip_remoto',
        'compartido',
        'clave_remoto',
        'usuario_sap',
        'licencia_sap'
    ];

    const labelsOpcionales = {
        monitor: 'Monitor',
        tarjeta_wifi: 'Wifi',
        usuario_remoto: 'Remoto',
        servidor: 'Servidor',
        ip_remoto: 'IP remoto',
        compartido: 'Compartido',
        clave_remoto: 'Clave remoto',
        usuario_sap: 'SAP',
        licencia_sap: 'Licencia SAP'
    };

    function tieneOpcionalesConDatos() {
        return camposOpcionales.some(id => {
            const el = document.getElementById(id);
            return el && String(el.value || '').trim() !== '';
        });
    }

    function setOpcionalesAbierto(abierto) {
        const bloque = document.getElementById('bloqueOpcionales');
        const btn = document.getElementById('btnToggleOptional');
        const hint = document.getElementById('optionalHint');
        if (!bloque || !btn) return;

        bloque.classList.toggle('collapsed', !abierto);
        btn.classList.toggle('open', abierto);
        btn.innerHTML = abierto
            ? '<i class="fas fa-minus"></i> Ocultar campos'
            : '<i class="fas fa-plus"></i> Agregar SAP';
        if (hint) hint.textContent = abierto ? 'Puedes completar SAP, remoto o periféricos.' : 'Oculto si no tiene SAP o accesos.';
    }

    function toggleOpcionales() {
        const bloque = document.getElementById('bloqueOpcionales');
        if (!bloque) return;
        setOpcionalesAbierto(bloque.classList.contains('collapsed'));
    }

    function actualizarResumenOpcionales() {
        // Resumen SAP en chips desactivado por solicitud.
        // Los datos quedan solo en los campos normales del formulario.
        const box = document.getElementById('resumenOpcionales');
        if (box) {
            box.innerHTML = '';
            box.classList.remove('show');
            box.style.display = 'none';
        }
    }

    function escapeHtml(value) {
        return String(value || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    document.addEventListener('input', function(e) {
        if (e.target && camposOpcionales.includes(e.target.id)) {
            actualizarResumenOpcionales();
        }
    });

    function normalizarMacJs(mac) {
        const raw = String(mac || '').toUpperCase().replace(/[^A-F0-9]/g, '');
        if (raw.length !== 12) return '';
        return raw.match(/.{1,2}/g).join('-');
    }

    function keyMacJs(mac) {
        return String(mac || '').toUpperCase().replace(/[^A-F0-9]/g, '');
    }

    function buscarEquipoLocalPorMac(mac) {
        const key = keyMacJs(mac);
        if (!key) return null;
        return equiposPorMac.find(e => keyMacJs(e.mac) === key) || null;
    }

    async function validarMacEnFormulario() {
        const macInput = document.getElementById('mac_asig');
        const box = document.getElementById('pcAsignadoInfo');
        const mac = normalizarMacJs(macInput.value);
        conflictoMacActual = null;
        document.getElementById('forzar_reasignar_mac').value = '0';

        if (!mac) {
            box.className = 'pc-card';
            box.innerHTML = '';
            return null;
        }

        macInput.value = mac;

        const rutActual = document.getElementById('rut_original').value || document.getElementById('rut').value || '';
        const nombreActual = document.getElementById('nombre').value || '';

        let data = null;
        try {
            const url = `usuarios.php?action=validar_mac&mac=${encodeURIComponent(mac)}&rut_actual=${encodeURIComponent(rutActual)}&nombre_actual=${encodeURIComponent(nombreActual)}`;
            const res = await fetch(url, {cache: 'no-store'});
            data = await res.json();
        } catch (e) {
            data = {ok:false};
        }

        const eqLocal = buscarEquipoLocalPorMac(mac);
        const eq = data && data.equipo ? data.equipo : eqLocal;

        if (eq) {
            if (!document.getElementById('nombre_equipo').value) document.getElementById('nombre_equipo').value = eq.nombre_equipo || '';
            if (!document.getElementById('windows').value) document.getElementById('windows').value = eq.windows || '';
            if (!document.getElementById('memoria').value) document.getElementById('memoria').value = eq.memoria || '';
            if (!document.getElementById('procesador').value) document.getElementById('procesador').value = eq.procesador || '';
            if (!document.getElementById('tipo_equipo').value) document.getElementById('tipo_equipo').value = eq.tipo_equipo || '';
        }

        if (data && data.conflicto && data.usuario) {
            conflictoMacActual = data;
            box.className = 'pc-card warning';
            box.innerHTML = `
                <strong><i class="fas fa-triangle-exclamation"></i> MAC ocupada</strong>
                <div class="muted">Esta MAC ya está asignada a <b>${data.usuario.nombre || 'otro usuario'}</b>${data.usuario.sucursal ? ' · ' + data.usuario.sucursal : ''}${data.usuario.nombre_equipo ? ' · ' + data.usuario.nombre_equipo : ''}</div>
                <div class="muted">Equipo detectado: <b>${eq?.nombre_equipo || mac}</b>${eq?.windows ? ' · ' + eq.windows : ''}${eq?.memoria ? ' · RAM ' + eq.memoria : ''}</div>
                <div class="mini-actions"><button type="button" class="btn-clear" onclick="abrirMacDuplicada()">Desvincular y asignar aquí</button></div>
            `;
            return data;
        }

        if (eq) {
            box.className = 'pc-card ok';
            box.innerHTML = `
                <strong><i class="fas fa-desktop"></i> PC encontrado</strong>
                <div class="muted">Equipo: <b>${eq.nombre_equipo || 'Sin nombre'}</b>${eq.windows ? ' · ' + eq.windows : ''}${eq.memoria ? ' · RAM ' + eq.memoria : ''}</div>
                <div class="muted">Asignación actual en equipos: <b>${eq.usuario_asignado || 'Sin usuario asignado'}</b>${eq.sucursal_usuario ? ' · ' + eq.sucursal_usuario : ''}</div>
            `;
        } else {
            box.className = 'pc-card info';
            box.innerHTML = `<strong><i class="fas fa-circle-info"></i> MAC disponible</strong><div class="muted">No se encontró asignada a otro usuario. Se puede guardar.</div>`;
        }

        return data;
    }

    function abrirMacDuplicada() {
        if (!conflictoMacActual || !conflictoMacActual.usuario) return;
        const u = conflictoMacActual.usuario;
        const eq = conflictoMacActual.equipo || {};
        document.getElementById('macDuplicadaInfo').innerHTML = `
            <b>MAC:</b> ${conflictoMacActual.mac}<br>
            <b>Equipo:</b> ${eq.nombre_equipo || u.nombre_equipo || 'Sin nombre'}<br>
            <b>Usuario actual:</b> ${u.nombre || 'Sin nombre'} ${u.sucursal ? '· ' + u.sucursal : ''}<br>
            <br>Si continúas, se quitará la MAC de ese usuario y se asignará al usuario que estás editando.
        `;
        document.getElementById('modalMacDuplicada').style.display = 'flex';
    }

    function cerrarMacDuplicada() {
        document.getElementById('modalMacDuplicada').style.display = 'none';
    }

    function desvincularYGuardar() {
        if (!puedeEditarUsuarios) return false;
        const enFicha = formularioPendiente === 'ficha';
        document.getElementById(enFicha ? 'f_forzar_reasignar_mac' : 'forzar_reasignar_mac').value = '1';
        cerrarMacDuplicada();
        submitPermitido = true;
        formularioPendiente = 'maestro';
        document.getElementById(enFicha ? 'formFicha' : 'formUsuario').submit();
    }


    function normalizarSucursalJs(value) {
        const raw = String(value || '').trim();
        const key = raw.toLowerCase()
            .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
            .replace(/[^a-z0-9 ]+/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();

        /*
           Antes esto mandaba a "Grupo" a los de Perú y a los Externos, aunque
           las dos son sucursales de verdad y tienen su propia opción: al
           editar un usuario le cambiaba la sucursal sin avisar. Ahora primero
           se busca la sucursal tal cual está guardada, y el mapa queda solo
           para los nombres viejos (Santiago era Casa Matriz, el CD es Valle
           Grande). Si no calza con ninguna opción se devuelve tal cual y el
           campo queda en blanco, para que se elija a mano.
        */
        const clave = v => String(v || '').trim().toLowerCase()
            .normalize('NFD').replace(/\p{Diacritic}/gu, '')
            .replace(/[^a-z0-9 ]+/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();

        const select = document.getElementById('sucursal');
        const opciones = select ? [...select.options].map(o => o.value).filter(v => v !== '') : [];

        const calce = opciones.find(o => clave(o) === key);
        if (calce) return calce;

        const map = {
            'santa rosa': 'Casa Matriz',
            'santiago': 'Casa Matriz',
            'casa matriz': 'Casa Matriz',
            'sala ventas': 'Sala de Ventas',
            'sala de ventas': 'Sala de Ventas',
            'cd valle grande': 'Valle Grande',
            'cd vallegrande': 'Valle Grande',
            'centro distribucion': 'Valle Grande',
            'centro de distribucion': 'Valle Grande',
            'centro distribucion valle grande': 'Valle Grande',
            'valle grande': 'Valle Grande',
            'vina del mar': 'Viña del Mar',
            'viña del mar': 'Viña del Mar'
        };

        const alias = map[key];
        if (!alias) return raw;

        return opciones.find(o => clave(o) === clave(alias)) || alias;
    }

    /*
       Deja un valor guardado dentro de un desplegable sin perderlo:
         1. si la opción existe tal cual, esa;
         2. si existe escrita distinto (tildes, mayúsculas), se usa la de la
            lista oficial — "Facturación" entra en "Facturacion";
         3. si no está en la lista (por ejemplo "Administracion", que quedó de
            antes), se agrega como opción para que no se borre al guardar.
       Sin esto el campo salía en blanco y guardar dejaba al usuario sin área.
    */
    function calzarOpcion(select, value) {
        const texto = String(value ?? '').trim();
        if (texto === '') return '';

        const clave = v => String(v || '').trim().toLowerCase()
            .normalize('NFD').replace(/\p{Diacritic}/gu, '')
            .replace(/[^a-z0-9 ]+/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();

        /* Se limpian las opciones agregadas para el usuario anterior. */
        [...select.querySelectorAll('option[data-agregada="1"]')].forEach(o => o.remove());

        const claveBuscada = clave(texto);
        const calce = [...select.options].find(o => o.value !== '' && clave(o.value) === claveBuscada);
        if (calce) return calce.value;

        const nueva = document.createElement('option');
        nueva.value = texto;
        nueva.textContent = texto;
        nueva.dataset.agregada = '1';
        select.appendChild(nueva);
        return texto;
    }

    function setValue(id, value) {
        const el = document.getElementById(id);
        if (!el) return;

        if (id === 'sucursal') {
            value = normalizarSucursalJs(value);
        }

        if (el.tagName === 'SELECT') {
            el.value = calzarOpcion(el, value);
            return;
        }

        if (el.type === 'date') {
            el.value = normalizarFecha(value);
        } else {
            el.value = value ?? '';
        }
    }

    function normalizarFecha(value) {
        if (!value || value === '0000-00-00' || String(value).toUpperCase() === 'NULL') return '';
        const s = String(value).trim();
        if (/^\d{4}-\d{2}-\d{2}$/.test(s)) return s;

        const d = new Date(s);
        if (isNaN(d.getTime())) return '';

        return d.toISOString().slice(0, 10);
    }
    let rutBloqueoPendiente = '';

    function bloquearUsuario(event, rut, nombre) {
        event.preventDefault();
        event.stopPropagation();
        if (!puedeEditarUsuarios) return false;

        rutBloqueoPendiente = String(rut || '').trim();
        if (!rutBloqueoPendiente) {
            mostrarAvisoBloqueo('Este usuario no tiene RUT válido para bloquear.');
            return;
        }

        const nombreTxt = String(nombre || '').trim();
        const info = document.getElementById('bloquearInfo');
        if (info) {
            info.innerHTML = nombreTxt
                ? '<b>' + escaparHtml(nombreTxt) + '</b><br><span>RUT: ' + escaparHtml(rutBloqueoPendiente) + '</span>'
                : '<b>Usuario seleccionado</b><br><span>RUT: ' + escaparHtml(rutBloqueoPendiente) + '</span>';
        }

        const modal = document.getElementById('modalBloquear');
        if (modal) modal.style.display = 'flex';
    }

    function cerrarModalBloquear() {
        rutBloqueoPendiente = '';
        const modal = document.getElementById('modalBloquear');
        if (modal) modal.style.display = 'none';
    }

    function confirmarBloqueoUsuario() {
        if (!puedeEditarUsuarios) return false;
        if (!rutBloqueoPendiente) return;
        window.location.href = 'usuarios.php?bloquear_rut=' + encodeURIComponent(rutBloqueoPendiente);
    }

    function mostrarAvisoBloqueo(msg) {
        const info = document.getElementById('bloquearInfo');
        if (info) info.textContent = msg;
        const modal = document.getElementById('modalBloquear');
        if (modal) modal.style.display = 'flex';
    }

    function escaparHtml(texto) {
        return String(texto || '')
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#039;');
    }

    function desbloquearUsuario(event, rut, nombre) {
        event.preventDefault();
        event.stopPropagation();
        if (!puedeEditarUsuarios) return false;

        rut = String(rut || '').trim();
        if (!rut) {
            alert('Este usuario no tiene RUT válido para desbloquear.');
            return;
        }

        const etiqueta = nombre ? ` a ${nombre}` : '';
        if (!confirm(`¿Desbloquear${etiqueta}? Volverá a aparecer en el listado de activos.`)) {
            return;
        }

        window.location.href = 'usuarios.php?desbloquear_rut=' + encodeURIComponent(rut);
    }


    function abrirMapaUsuario(rut) {
        rut = String(rut || '').trim();
        if (!rut) {
            alert('Este usuario no tiene RUT válido para abrir el mapa.');
            return;
        }
        window.location.href = 'mapa.php?rut=' + encodeURIComponent(rut);
    }

    /*
       El maestro arranca a la misma altura que la tabla, no arriba del todo: lo
       que está sobre la tabla (título, aviso y buscador) cambia de alto según el
       texto, así que en vez de un número fijo se mide y se aplica.
    */
    function alinearMaestroConListado() {
        const col = document.getElementById('maestroUsuario');
        const caja = col ? col.querySelector('.box') : null;
        const form = document.getElementById('formUsuario');
        const tabla = document.querySelector('.table-scroll');
        if (!col || !caja || !form || !tabla) return;

        col.style.paddingTop = '0px';
        const dif = Math.round(tabla.getBoundingClientRect().top - col.getBoundingClientRect().top);
        if (dif <= 0) return;

        /* Se baja solo lo que sobre: alto que necesita el maestro completo es la
           caja más lo que al formulario no le alcanza a mostrar. Si no alcanza,
           se queda arriba — vale más ver los campos que la simetría. */
        const necesita = caja.clientHeight + (form.scrollHeight - form.clientHeight);
        const sobra = Math.round(col.clientHeight - necesita);
        col.style.paddingTop = Math.max(0, Math.min(dif, sobra)) + 'px';
    }

    document.addEventListener('DOMContentLoaded', alinearMaestroConListado);
    window.addEventListener('resize', alinearMaestroConListado);
    window.addEventListener('load', alinearMaestroConListado);

    /* =========================================================
       LA FICHA DE LA PERSONA
       El panel de la derecha muestra la ficha completa que ya existe en
       mapa.php: datos, teléfono, computador, impresión, correo, remoto y SAP.
       ========================================================= */
    function inicialesDe(nombre) {
        const partes = String(nombre || '').trim().split(/\s+/).filter(Boolean);
        if (!partes.length) return '··';
        if (partes.length === 1) return partes[0].substring(0, 2).toUpperCase();
        return (partes[0][0] + partes[1][0]).toUpperCase();
    }

    /* Vale como dato lo que no sea vacío ni un relleno tipo "SINPC" o "N/A". */
    function valorFicha(v) {
        const t = String(v ?? '').trim();
        if (t === '') return '';
        if (['SINPC', 'SIN PC', 'N/A', 'NA', 'NULL', '-', '—', '0000-00-00', 'SININFO'].includes(t.toUpperCase())) return '';
        return t;
    }

    /* Un dato de solo lectura, con su rótulo arriba. */
    function datoFicha(rotulo, valor, opciones) {
        const o = opciones || {};
        const v = valorFicha(valor);
        const clases = 'valor' + (o.mono ? ' mono' : '') + (v === '' ? ' vacio' : '');
        const texto = v === '' ? (o.vacio || 'No registra') : escaparHtml(v);
        return '<div class="ficha-dato' + (o.ancho ? ' ancho' : '') + '">' +
               '<span class="rotulo">' + escaparHtml(rotulo) + '</span>' +
               '<span class="' + clases + '">' + texto + '</span></div>';
    }

    /*
       Un campo editable de la ficha. Lleva el mismo "name" que en el maestro,
       porque los dos formularios guardan por el mismo camino, y el id con "f_"
       para no repetirse. Los desplegables copian sus opciones del maestro, así
       las listas de área, cargo y sucursal no se escriben dos veces.
    */
    function campoFicha(rotulo, nombre, valor, opciones) {
        const o = opciones || {};
        const v = String(valor ?? '').trim();
        const id = 'f_' + nombre;
        const clase = 'form-control' + (o.mono ? ' mono-campo' : '');
        let control;

        if (o.opcionesDe) {
            const molde = document.getElementById(o.opcionesDe);
            control = '<select class="' + clase + '" name="' + nombre + '" id="' + id + '">' +
                      (molde ? molde.innerHTML : '') + '</select>';
        } else if (o.textarea) {
            control = '<textarea class="' + clase + '" name="' + nombre + '" id="' + id + '" placeholder="' +
                      escaparHtml(o.pista || '') + '">' + escaparHtml(v) + '</textarea>';
        } else {
            control = '<input type="' + (o.tipo || 'text') + '" class="' + clase + '" name="' + nombre +
                      '" id="' + id + '" value="' + escaparHtml(o.tipo === 'date' ? (v.substring(0, 10) === '0000-00-00' ? '' : v.substring(0, 10)) : v) +
                      '" placeholder="' + escaparHtml(o.pista || '') + '"' +
                      (o.soloLectura ? ' readonly' : '') + (o.alCambiar ? ' onchange="' + o.alCambiar + '"' : '') + '>';
        }

        return '<div class="ficha-dato' + (o.ancho ? ' ancho' : '') + '">' +
               '<label class="rotulo" for="' + id + '">' + escaparHtml(rotulo) + '</label>' +
               control + '</div>';
    }

    /* Deja seleccionado el valor que trae el usuario en los desplegables recién
       dibujados, agregando la opción si no estuviera en la lista. */
    function ajustarSelectsFicha(u) {
        [['f_area', u.area], ['f_cargo', u.cargo], ['f_sucursal', u.sucursal], ['f_bloqueado', u.bloqueado]].forEach(([id, valor]) => {
            const sel = document.getElementById(id);
            if (!sel) return;
            if (id === 'f_bloqueado') {
                const esSi = ['si', 'sí', '1', 'bloqueado'].includes(String(valor || '').trim().toLowerCase());
                sel.value = esSi ? 'Si' : 'No';
                return;
            }
            sel.value = calzarOpcion(sel, valor);
        });
    }

    /*
       Un campo que no se muestra pero igual viaja al guardar. Hace falta porque el
       guardado escribe TODAS las columnas del usuario: un dato que no viaje en el
       formulario se borraría.
    */
    /* Una fecha lista para guardar: solo aaaa-mm-dd, y vacía si viene en cero. */
    function fechaParaGuardar(v) {
        const t = String(v ?? '').trim().substring(0, 10);
        if (t === '' || t === '0000-00-00' || t.toUpperCase() === 'NULL') return '';
        return t;
    }

    function ocultoFicha(nombre, valor) {
        return '<input type="hidden" name="' + nombre + '" id="f_' + nombre + '" value="' +
               escaparHtml(String(valor ?? '')) + '">';
    }

    function grupoFicha(titulo, datosHtml) {
        return '<div class="ficha-grupo"><h3 class="ficha-grupo-titulo">' + escaparHtml(titulo) + '</h3>' +
               '<div class="ficha-datos">' + datosHtml + '</div></div>';
    }

    function vacioFicha(texto) {
        return '<div class="ficha-vacio"><i class="fas fa-circle-info"></i>' + escaparHtml(texto) + '</div>';
    }

    function fechaFicha(v) {
        const t = valorFicha(v);
        if (t === '') return '';
        const p = t.substring(0, 10).split('-');
        return p.length === 3 ? (p[2] + '-' + p[1] + '-' + p[0]) : t;
    }

    /*
       Llena las cinco pestañas con la ficha que devuelve el servidor, todo
       editable. Los apartados son los mismos del mapa relacional: quién es, su
       computador, su impresión, su anexo y sus accesos.
    */
    /* Las compras de la persona: una tarjeta por carpeta con sus documentos.
       Cada documento se abre directo; "Abrir carpeta" lleva a Gestión de
       compras con esa carpeta abierta. */
    function comprasDeLaFicha(compras) {
        if (!compras.length) {
            return vacioFicha('No tiene compras asignadas. Se asignan en Gestión de compras, pestaña Carpetas, eligiendo a la persona en "Corresponde a".');
        }
        const icono = n => {
            const ext = String(n).split('.').pop().toLowerCase();
            if (ext === 'pdf') return 'fa-file-pdf ico-pdf';
            if (['xlsx', 'xlsm', 'xls', 'csv'].includes(ext)) return 'fa-file-excel ico-xls';
            if (['docx', 'doc'].includes(ext)) return 'fa-file-word ico-doc';
            if (['jpg', 'jpeg', 'png', 'gif', 'webp'].includes(ext)) return 'fa-file-image';
            return 'fa-file-lines';
        };
        const fecha = f => { const m = String(f || '').match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? m[3] + '-' + m[2] + '-' + m[1] : ''; };
        return '<div class="ficha-grupo"><h3 class="ficha-grupo-titulo">' +
            (compras.length === 1 ? '1 compra' : compras.length + ' compras') + '</h3>' +
            compras.map(c =>
                '<div class="ficha-compra">' +
                    '<div class="ficha-compra-cab">' +
                        '<i class="fas fa-folder"></i>' +
                        '<div class="ficha-compra-nombre"><b>' + escaparHtml(c.nombre) + '</b>' +
                            '<small>' + c.archivos.length + (c.archivos.length === 1 ? ' documento' : ' documentos') +
                            (fecha(c.fecha) ? ' · subida el ' + fecha(c.fecha) : '') + '</small></div>' +
                        '<a class="ficha-compra-abrir" href="gestion_compras.php?carpeta=' + Number(c.id) + '" target="_blank" rel="noopener">Abrir carpeta</a>' +
                    '</div>' +
                    (c.archivos.length
                        ? '<ul class="ficha-compra-docs">' + c.archivos.map(a =>
                            '<li><a href="descargar_gestion_compra.php?archivo=' + Number(a.id) + '" target="_blank" rel="noopener">' +
                            '<i class="fas ' + icono(a.nombre) + '"></i> ' + escaparHtml(a.nombre) + '</a></li>').join('') + '</ul>'
                        : '') +
                '</div>'
            ).join('') + '</div>';
    }

    function pintarFichaUsuario(u) {
        const rutCompleto = valorFicha(u.rut) + (valorFicha(u.dv) ? '-' + u.dv : '');

        /* Los ocultos que identifican a quién se está guardando. */
        document.getElementById('f_rut_original').value = u.rut || '';
        document.getElementById('f_rut').value = u.rut || '';
        document.getElementById('f_dv').value = u.dv || '';
        document.getElementById('f_forzar_reasignar_mac').value = '0';

        /* --- Usuario ---
           Los mismos campos del maestro de la izquierda y en el mismo orden: RUT,
           nombre, área, cargo, sucursal, bloqueado y después el correo. El RUT se
           escribe en un campo visible y se reparte solo en rut + dígito
           verificador, igual que arriba. */
        document.getElementById('fichaPanelUsuario').innerHTML =
            grupoFicha('Datos del usuario',
                '<div class="ficha-dato ancho">' +
                '<label class="rotulo" for="f_rut_visible">RUT <span class="rotulo-nota">opcional</span></label>' +
                '<div class="ficha-fila-rut">' +
                '<input type="text" class="form-control mono-campo" id="f_rut_visible" autocomplete="off" ' +
                'placeholder="Ej: 11.111.111-1 o déjalo vacío" value="' + escaparHtml(rutCompleto) + '" ' +
                'oninput="sincronizarRutDeLaFicha()" onblur="sincronizarRutDeLaFicha()">' +
                '<button type="button" class="btn-rut-ficha" onclick="rutProvisorioEnFicha()">' +
                '<i class="fas fa-wand-magic-sparkles"></i> Sin RUT</button>' +
                '</div>' +
                '<small class="ficha-pista">Si no tiene RUT puedes dejarlo vacío o usar un RUT provisorio. Igual se guarda.</small>' +
                '</div>' +
                campoFicha('Nombre completo', 'nombre', u.nombre, {ancho: true}) +
                campoFicha('Área', 'area', u.area, {opcionesDe: 'area'}) +
                campoFicha('Cargo / perfil', 'cargo', u.cargo, {opcionesDe: 'cargo'}) +
                campoFicha('Sucursal', 'sucursal', u.sucursal, {opcionesDe: 'sucursal'}) +
                campoFicha('Bloqueado', 'bloqueado', u.bloqueado, {opcionesDe: 'bloqueado'})
            ) +
            grupoFicha('Datos del correo',
                campoFicha('Correo electrónico', 'correo', u.correo, {ancho: true, tipo: 'email'}) +
                campoFicha('Pass correo', 'pass_correo', u.pass_correo, {mono: true, ancho: true,
                    pista: 'Clave/código del correo para guardar credenciales'}) +
                /* Sexo y las fechas no se muestran: no se usan en el día a día.
                   Viajan escondidos para que guardar no los borre. */
                ocultoFicha('sexo', u.sexo) +
                ocultoFicha('fecha_ingreso', fechaParaGuardar(u.fecha_ingreso)) +
                ocultoFicha('f_desvinculado', fechaParaGuardar(u.f_desvinculado))
            );

        /* --- Equipo / PC ---
           El mismo formulario del PC que tiene el mapa relacional: se edita el
           computador que tiene, se le asigna otro del inventario, o se registra
           uno nuevo con todos los campos en blanco. */
        const equipos = Array.isArray(u.equipos) ? u.equipos : [];
        const suyo = equipos.find(e => e.es_de_la_ficha) || null;
        const otros = equipos.filter(e => !e.es_de_la_ficha);
        const tieneMac = !!valorFicha(u.mac_asig);

        let htmlPc = '<input type="hidden" name="ficha_pc" value="1">';

        /*
           Acá había dos carteles: uno decía "Editando el PC de esta persona: X · MAC"
           y el otro "Esta persona no tiene PC asignado…". Los dos ocupaban una franja
           entera para repetir lo que ya se ve en los campos de abajo, así que se
           sacaron.

           El de los equipos de más SÍ se queda, porque es lo único que avisa que la
           persona tiene otro computador a su nombre en el inventario y que este
           formulario edita uno solo. Va como una línea chica, no como cartel.
        */
        if (otros.length) {
            htmlPc += '<div class="ficha-otros-equipos">' +
                      '<i class="fas fa-layer-group"></i> Tiene ' + otros.length + ' equipo(s) más a su nombre: ' +
                      otros.map(e => '<b>' + escaparHtml(valorFicha(e.nombre_equipo) || valorFicha(e.mac)) + '</b>').join(', ') +
                      '</div>';
        }

        /*
           El botón "Crear PC nuevo" va en la MISMA fila que el campo de búsqueda, no
           al costado del bloque completo: el bloque incluye el rótulo arriba y la
           pista abajo, así que alineándolo con el bloque el botón quedaba flotando a
           la altura del rótulo.
        */
        htmlPc += selectDeEquipos();

        htmlPc += grupoFicha('Identificación del equipo',
            campoFicha('Tipo de equipo', 'tipo_equipo', u.tipo_equipo, {pista: 'Notebook / PC / All in One'}) +
            campoFicha('Nombre del equipo', 'nombre_equipo', u.nombre_equipo, {pista: 'Ej: 13-HENRIQUEZ-NB'}) +
            campoFicha('MAC principal', 'mac_asig', u.mac_asig, {mono: true, pista: 'AA-BB-CC-DD-EE-FF', alCambiar: 'validarMacDeLaFicha()'}) +
            campoFicha('Marca / modelo', 'eq_marca_modelo', suyo ? suyo.marca_modelo : '', {pista: 'Lenovo / Dell / HP'}) +
            campoFicha('Número de serie', 'eq_numero_serie', suyo ? suyo.numero_serie : '', {mono: true, pista: 'S/N'})
        );

        htmlPc += grupoFicha('Hardware',
            campoFicha('Procesador', 'procesador', u.procesador, {pista: 'i5 / i7 / Ryzen'}) +
            campoFicha('Memoria RAM', 'memoria', u.memoria, {pista: '8 / 16 / 20GB'}) +
            campoFicha('Tipo de disco', 'eq_tipo_disco', suyo ? suyo.tipo_disco : '', {pista: 'SSD / HDD'}) +
            campoFicha('Monitor', 'monitor', u.monitor, {pista: 'Ej: Samsung 24 / Sin monitor'})
        );

        htmlPc += grupoFicha('Software y estado',
            campoFicha('Sistema operativo', 'windows', u.windows, {pista: 'W10 / W11'}) +
            campoFicha('Key / licencia Windows', 'eq_nlicencia', suyo ? suyo.nlicencia : '', {mono: true, pista: 'XXXXX-XXXXX-XXXXX'}) +
            /* La tarjeta wifi se guarda en dos lados: en la ficha de la persona y en
               el inventario de equipos. Si en la ficha está vacía se muestra la del
               inventario, así al guardar no se pierde. */
            campoFicha('Tarjeta wifi', 'tarjeta_wifi', valorFicha(u.tarjeta_wifi) || (suyo ? suyo.wifi : ''), {pista: 'Sí / No'}) +
            campoFicha('Estado del PC', 'eq_estado_equipo', suyo ? suyo.estado_equipo : '', {pista: 'PC nuevo / PC usado'}) +
            campoFicha('Fecha de compra', 'eq_fecha_compra', suyo ? suyo.fecha_compra : '', {tipo: 'date'})
        );

        htmlPc += '<div id="f_pcAsignadoInfo" class="pc-card"></div>';
        document.getElementById('fichaPanelPc').innerHTML = htmlPc;

        /* --- Impresora ---
           Arriba la que usa hoy, después el buscador del maestro de impresoras
           para cambiársela por otra sin escribir la línea a mano. */
        const imp = valorFicha(u.impresora_asig);
        document.getElementById('fichaPanelImpresora').innerHTML =
            '<div id="f_impresoraQueUsa"></div>' +
            buscadorDeImpresoras() +
            /* La línea tal cual se guarda no se muestra: se arma sola al elegir la
               impresora del maestro. Viaja escondida para no perderla. */
            ocultoFicha('impresora_asig', u.impresora_asig);
        pintarImpresoraQueUsa(imp);

        /* --- Anexo y celular ---
           Igual que en el mapa relacional: el anexo NO se escribe a mano, se elige
           del maestro de anexos telefónicos. Los que ya tiene otra persona quedan
           marcados como ocupados y no se pueden apretar. */
        document.getElementById('fichaPanelAnexo').innerHTML =
            grupoFicha('Anexo',
                buscadorDeAnexos(u.anexo, u.nombre) +
                campoFicha('Anexo', 'anexo', u.anexo, {mono: true, soloLectura: true, pista: 'Selecciona desde el maestro'}) +
                datoFicha('Usuario', u.nombre) +
                campoFicha('MAC anexo', 'mac_celular', u.mac_celular, {ancho: true, mono: true, pista: '44:DB:26:XX:XX:XX'}) +
                /* El botón de quitar sale solo si la persona tiene un anexo: sin anexo
                   no hay nada que quitar y confundía. Aparece y desaparece según se
                   elija o se quite uno, sin recargar. */
                '<div class="ficha-dato ancho" id="f_cajaQuitarAnexo"' +
                (valorFicha(u.anexo) !== '' ? '' : ' style="display:none;"') + '>' +
                '<button type="button" class="btn-quitar-anexo" onclick="quitarAnexoDeLaFicha()">' +
                '<i class="fas fa-link-slash"></i> Quitar el anexo de esta persona</button></div>' +
                /* Número fijo y modelo del teléfono no se muestran: casi nadie los
                   tiene. Viajan escondidos para que guardar no los borre. */
                ocultoFicha('numero_fijo', u.numero_fijo) +
                ocultoFicha('modelo_telefono_fijo', u.modelo_telefono_fijo)
            ) +
            grupoFicha('Celular',
                campoFicha('Número celular', 'celular', u.celular, {mono: true, pista: '+56 9 1234 5678'}) +
                campoFicha('Equipo / modelo', 'modelo_celular', u.modelo_celular, {pista: 'Ej: Samsung Galaxy A07'}) +
                campoFicha('Fecha de entrega', 'fecha_entrega_celular', u.fecha_entrega_celular, {tipo: 'date'})
            );

        /* --- Accesos: remoto, SAP y cotizador ---
           Los mismos datos del maestro de remotos: se elige un usuario remoto ya
           creado del catálogo y quedan la sucursal, el nombre, el cargo, el
           usuario nuevo, la clave, el servidor y la IP. */
        document.getElementById('fichaPanelRemoto').innerHTML =
            grupoFicha('Acceso remoto',
                buscadorDeRemotos(u) +
                datoFicha('Sucursal', u.sucursal) +
                datoFicha('Nombre', u.nombre) +
                campoFicha('Cargo', 'licencia_sap', u.licencia_sap, {pista: 'Ej: Jefe Sucursal'}) +
                campoFicha('Usuario nuevo', 'usuario_remoto', u.usuario_remoto, {mono: true, pista: 'Ej: Antofagasta01'}) +
                campoFicha('Claves', 'clave_remoto', u.clave_remoto, {mono: true, pista: 'Clave del remoto'}) +
                selectServidorFicha(u.servidor) +
                campoFicha('IP del servidor', 'ip_remoto', u.ip_remoto, {ancho: true, mono: true, pista: 'Ej: 216.241.24.107:55008'}) +
                /* Compartido con no se muestra: nadie lo usa. Viaja escondido para
                   que guardar no lo borre. */
                ocultoFicha('compartido', u.compartido)
            ) +
            grupoFicha('SAP',
                campoFicha('Usuario SAP', 'usuario_sap', u.usuario_sap, {mono: true}) +
                campoFicha('Clave SAP', 'clave_sap', u.clave_sap, {mono: true})
            ) +
            grupoFicha('Cotizador',
                campoFicha('Cotizador', 'cotizador', u.cotizador, {pista: 'Ej: Cotizador web, GVentas1'}) +
                campoFicha('Clave del cotizador', 'clave_cotizador', u.clave_cotizador, {mono: true})
            );

        /* --- Compras ---
           Las carpetas de Gestión de compras enlazadas a esta persona. Solo se
           miran: se asignan desde Gestión de compras → Carpetas. */
        document.getElementById('fichaPanelCompras').innerHTML = comprasDeLaFicha(u.compras || []);

        /* Los desplegables quedan con el valor de la persona. */
        ajustarSelectsFicha(u);

        /* El punto amarillo: se prende donde la persona tiene algo. */
        const tieneTel = [u.anexo, u.numero_fijo, u.celular, u.modelo_celular, u.mac_celular].some(x => valorFicha(x));
        const tieneRem = [u.usuario_remoto, u.servidor, u.ip_remoto, u.clave_remoto, u.usuario_sap, u.licencia_sap, u.cotizador].some(x => valorFicha(x));
        const conDatos = { pc: equipos.length > 0 || !!valorFicha(u.mac_asig), impresora: imp !== '', anexo: tieneTel, remoto: tieneRem,
                           compras: (u.compras || []).length > 0 };
        document.querySelectorAll('#fichaPestanas .ficha-pestana').forEach(b => {
            b.classList.toggle('con-datos', !!conDatos[b.dataset.tab]);
        });
    }

    /*
       El desplegable con todos los equipos del inventario, para asignarle uno sin
       escribir la MAC. Sale de equiposPorMac, que ya viene con la página.
    */
    /*
       BUSCADOR DE EQUIPOS
       Antes esto era un desplegable con los 447 equipos: primero los 166 libres y
       después los que ya tiene alguien. Para encontrar el PC de una persona había
       que bajar 166 líneas, así que en la práctica los asignados no se veían.

       Ahora se escribe y se busca por el nombre del PC, por la MAC o por LA PERSONA
       QUE LO TIENE, que es como uno lo piensa: "el computador de Rodrigo".
    */
    function selectDeEquipos() {
        const libres = (equiposPorMac || []).filter(e => valorFicha(e.usuario_asignado) === '').length;
        const tomados = (equiposPorMac || []).length - libres;
        return '<div class="ficha-dato busca-equipo">' +
               '<label class="rotulo" for="f_buscaEquipo">Asignarle un computador ya registrado</label>' +
               /* El campo y el botón, uno al lado del otro y del mismo alto. */
               '<div class="busca-equipo-fila">' +
               /* La lista va dentro del campo, no del bloque: así cae justo debajo del
                  input y no más abajo de la pista. */
               '<div class="busca-equipo-campo">' +
               '<input type="text" class="form-control" id="f_buscaEquipo" autocomplete="off" ' +
               'placeholder="Escribe el nombre del PC, la MAC o la persona que lo tiene..." ' +
               'oninput="buscarEquipoParaFicha(this.value)" onfocus="buscarEquipoParaFicha(this.value)">' +
               '<div class="busca-equipo-lista" id="f_buscaEquipoLista"></div>' +
               '</div>' +
               '<button type="button" class="btn-pc-nuevo" onclick="pcNuevoEnFicha()">' +
               '<i class="fas fa-plus-circle"></i> Crear PC nuevo</button>' +
               '</div>' +
               '<small class="ficha-pista">' + libres + ' sin dueño y ' + tomados + ' ya asignados. ' +
               'Si eliges uno que tiene otra persona, se le quita a esa persona al guardar.</small>' +
               '</div>';
    }

    /*
       Muestra los equipos que calzan con lo escrito. Los que no tiene nadie van
       primero, y los que son de alguien salen marcados con el nombre de quién los
       tiene, para no llevárselo por delante sin darse cuenta.
    */
    function buscarEquipoParaFicha(texto) {
        const caja = document.getElementById('f_buscaEquipoLista');
        if (!caja) return;

        const busca = String(texto || '').trim().toLowerCase();
        if (busca.length < 2) {
            caja.classList.remove('abierta');
            caja.innerHTML = '';
            return;
        }

        const libres = [], tomados = [];
        (equiposPorMac || []).forEach(e => {
            const mac = valorFicha(e.mac);
            if (mac === '') return;
            const nombre = valorFicha(e.nombre_equipo) || 'Equipo sin nombre';
            const quien = valorFicha(e.usuario_asignado);
            const suc = valorFicha(e.sucursal_usuario);

            /* Se busca en todo lo que la persona podría escribir. */
            const donde = (nombre + ' ' + mac + ' ' + quien + ' ' + suc + ' ' +
                           valorFicha(e.marca_modelo) + ' ' + valorFicha(e.numero_serie)).toLowerCase();
            if (donde.indexOf(busca) === -1) return;

            const fila =
                '<button type="button" class="busca-equipo-op' + (quien ? ' ocupado' : '') + '" ' +
                'onclick="elegirEquipoDeInventario(\'' + escaparHtml(mac).replace(/'/g, "\\'") + '\')">' +
                '<b>' + escaparHtml(nombre) + '</b>' +
                '<span class="mac">' + escaparHtml(mac) + '</span>' +
                (quien
                    ? '<span class="tiene"><i class="fas fa-user"></i> lo tiene ' + escaparHtml(quien) +
                      (suc ? ' · ' + escaparHtml(suc) : '') + '</span>'
                    : '<span class="libre">sin dueño</span>') +
                '</button>';
            (quien === '' ? libres : tomados).push(fila);
        });

        const total = libres.length + tomados.length;
        if (total === 0) {
            caja.innerHTML = '<div class="busca-equipo-nada">Ningún equipo calza con eso. ' +
                             'Puedes usar <b>Crear PC nuevo</b>.</div>';
        } else {
            caja.innerHTML =
                (libres.length ? '<div class="busca-equipo-titulo">Sin dueño (' + libres.length + ')</div>' + libres.slice(0, 25).join('') : '') +
                (tomados.length ? '<div class="busca-equipo-titulo ojo">Los tiene otra persona (' + tomados.length + ')</div>' + tomados.slice(0, 25).join('') : '') +
                (total > 50 ? '<div class="busca-equipo-nada">Hay ' + total + ' resultados. Escribe algo más para achicar la lista.</div>' : '');
        }
        caja.classList.add('abierta');
    }

    /* Se cierra al apretar fuera del buscador. */
    document.addEventListener('click', function (e) {
        const caja = document.getElementById('f_buscaEquipoLista');
        if (!caja || !caja.classList.contains('abierta')) return;
        if (e.target.closest('.busca-equipo')) return;
        caja.classList.remove('abierta');
    });

    /* Se eligió uno del inventario: se copian sus datos a la ficha. */
    function elegirEquipoDeInventario(mac) {
        if (!mac) return;
        const buscado = keyMacJs(mac);
        const e = (equiposPorMac || []).find(x => keyMacJs(x.mac || '') === buscado);
        if (!e) return;

        /*
           Si el equipo es de otra persona, se avisa con nombre y apellido y se
           pregunta una sola vez. Al aceptar queda marcado el "forzar": al guardar,
           el sistema le quita el PC a esa persona y se lo deja a esta, sin tener que
           andar buscando el botón de desvincular.
        */
        const duenoActual = valorFicha(e.usuario_asignado);
        if (duenoActual !== '') {
            const suc = valorFicha(e.sucursal_usuario);
            const quienEdito = (document.getElementById('f_nombre') || {}).value || 'esta persona';
            const ok = confirm(
                'Este computador lo tiene ' + duenoActual + (suc ? ' (' + suc + ')' : '') + '.\n\n' +
                'Si sigues, al guardar se le quita a ' + duenoActual + ' y queda para ' + quienEdito + '.\n' +
                'A ' + duenoActual + ' le van a quedar los campos de su PC en blanco.\n\n' +
                '¿Seguir?'
            );
            if (!ok) return;
        }

        const poner = (id, v) => { const el = document.getElementById(id); if (el) el.value = v || ''; };
        poner('f_mac_asig', e.mac);
        poner('f_nombre_equipo', e.nombre_equipo);
        poner('f_tipo_equipo', e.tipo_equipo);
        poner('f_windows', e.windows);
        poner('f_procesador', e.procesador);
        poner('f_memoria', e.memoria);
        /* Los demás datos del equipo también, si vienen: así la ficha queda
           completa sin tener que copiarlos a mano. */
        poner('f_eq_marca_modelo', e.marca_modelo);
        poner('f_eq_numero_serie', e.numero_serie);

        /* Se cierra el buscador y queda escrito qué equipo se eligió. */
        const caja = document.getElementById('f_buscaEquipoLista');
        if (caja) { caja.classList.remove('abierta'); caja.innerHTML = ''; }
        const campoBusca = document.getElementById('f_buscaEquipo');
        if (campoBusca) {
            campoBusca.value = (valorFicha(e.nombre_equipo) || e.mac) +
                               (duenoActual ? '  —  se le quita a ' + duenoActual : '');
        }

        /* La validación se encarga del aviso y de marcar el traspaso. */
        validarMacDeLaFicha();
    }

    /*
       "Crear PC nuevo": deja todos los campos del computador en blanco para
       registrar uno que no está en el inventario. No toca los datos de la persona.
    */
    function pcNuevoEnFicha() {
        ['f_mac_asig', 'f_nombre_equipo', 'f_tipo_equipo', 'f_windows', 'f_procesador',
         'f_memoria', 'f_monitor', 'f_tarjeta_wifi', 'f_eq_marca_modelo', 'f_eq_numero_serie',
         'f_eq_tipo_disco', 'f_eq_nlicencia', 'f_eq_estado_equipo', 'f_eq_fecha_compra'
        ].forEach(id => { const el = document.getElementById(id); if (el) el.value = ''; });

        /* El buscador queda en blanco y su lista cerrada. */
        const elegir = document.getElementById('f_buscaEquipo');
        if (elegir) elegir.value = '';
        const listaEq = document.getElementById('f_buscaEquipoLista');
        if (listaEq) { listaEq.classList.remove('abierta'); listaEq.innerHTML = ''; }

        const aviso = document.getElementById('f_pcAsignadoInfo');
        if (aviso) { aviso.className = 'pc-card'; aviso.innerHTML = ''; }

        conflictoMacFicha = null;
        const forzar = document.getElementById('f_forzar_reasignar_mac');
        if (forzar) forzar.value = '0';

        const primero = document.getElementById('f_tipo_equipo');
        if (primero) primero.focus();
    }

    /* "Usar este": pasa la MAC de ese equipo al campo y completa lo que falte. */
    function usarEquipoEnFicha(e) {
        const poner = (id, v) => { const el = document.getElementById(id); if (el && !String(el.value || '').trim()) el.value = v || ''; };
        const mac = document.getElementById('f_mac_asig');
        if (mac) mac.value = e.mac || '';
        poner('f_nombre_equipo', e.nombre_equipo);
        poner('f_tipo_equipo', e.tipo_equipo);
        poner('f_windows', e.windows);
        poner('f_procesador', e.procesador);
        poner('f_memoria', e.memoria);
        validarMacDeLaFicha();
    }

    /* La misma comprobación del maestro, pero sobre los campos de la ficha:
       avisa si esa MAC ya la tiene otra persona y completa los datos del equipo. */
    /* Devuelve la promesa del chequeo, así quien la llama puede esperar el resultado. */
    function validarMacDeLaFicha() {
        const campo = document.getElementById('f_mac_asig');
        const aviso = document.getElementById('f_pcAsignadoInfo');
        if (!campo || !aviso) return Promise.resolve();

        const mac = normalizarMacJs(campo.value || '');
        document.getElementById('f_forzar_reasignar_mac').value = '0';
        conflictoMacFicha = null;
        if (mac === '') { aviso.className = 'pc-card'; aviso.innerHTML = ''; return Promise.resolve(); }
        campo.value = mac;

        const rutActual = document.getElementById('f_rut_original').value || '';
        return fetch('usuarios.php?action=validar_mac&mac=' + encodeURIComponent(mac) + '&rut_actual=' + encodeURIComponent(rutActual))
            .then(r => r.json())
            .then(d => {
                if (!d || !d.ok) { aviso.className = 'pc-card'; aviso.innerHTML = ''; return; }

                if (d.equipo) {
                    const poner = (id, v) => { const el = document.getElementById(id); if (el && !String(el.value || '').trim()) el.value = v || ''; };
                    poner('f_nombre_equipo', d.equipo.nombre_equipo);
                    poner('f_windows', d.equipo.windows);
                    poner('f_memoria', d.equipo.memoria);
                    poner('f_procesador', d.equipo.procesador);
                    poner('f_tipo_equipo', d.equipo.tipo_equipo);
                }

                if (d.conflicto && d.usuario) {
                    conflictoMacFicha = d.usuario;
                    /*
                       El aviso decía "al guardar se le quitará a esa persona", pero el
                       flag quedaba en 0 y el servidor rechazaba el guardado con un
                       error. Prometía algo que no pasaba. Ahora se marca de verdad: se
                       avisa acá y el traspaso ocurre al guardar.
                    */
                    const forzarAhora = document.getElementById('f_forzar_reasignar_mac');
                    if (forzarAhora) forzarAhora.value = '1';

                    aviso.className = 'pc-card warning';
                    aviso.innerHTML = '<strong><i class="fas fa-arrow-right-arrow-left"></i> Este PC lo tiene ' +
                                      escaparHtml(d.usuario.nombre || 'otra persona') + '</strong>' +
                                      '<span class="muted">Al guardar se le quita a ' +
                                      escaparHtml(d.usuario.nombre || 'esa persona') +
                                      (d.usuario.sucursal ? ' (' + escaparHtml(d.usuario.sucursal) + ')' : '') +
                                      ' y queda asignado a esta persona. Si no querías eso, aprieta Cancelar cambios.</span>';
                } else if (d.equipo) {
                    aviso.className = 'pc-card ok';
                    aviso.innerHTML = '<strong>Equipo encontrado: ' + escaparHtml(d.equipo.nombre_equipo || 'sin nombre') + '</strong>' +
                                      '<span class="muted">' + escaparHtml([d.equipo.tipo_equipo, d.equipo.marca_modelo, d.equipo.numero_serie].filter(Boolean).join(' · ')) + '</span>';
                } else {
                    aviso.className = 'pc-card info';
                    aviso.innerHTML = '<strong>Esta MAC no está en el inventario de equipos</strong>' +
                                      '<span class="muted">Se guardará igual en la ficha de la persona.</span>';
                }
            })
            .catch(() => { aviso.className = 'pc-card'; aviso.innerHTML = ''; });
    }

    let conflictoMacFicha = null;

    /* Solo los números, para comparar anexos que vienen del Excel con espacios
       o formatos raros. */
    function soloNumerosFicha(v) {
        return String(v ?? '').replace(/\D+/g, '');
    }

    /*
       El RUT del panel: se escribe completo en un campo y se reparte solo en rut y
       dígito verificador, que es como lo guarda la base. Mismo criterio que el
       maestro de la izquierda.
    */
    function sincronizarRutDeLaFicha() {
        const visible = document.getElementById('f_rut_visible');
        const rut = document.getElementById('f_rut');
        const dv = document.getElementById('f_dv');
        if (!visible || !rut || !dv) return;

        const limpio = String(visible.value || '').replace(/[^0-9kK]/g, '').toUpperCase();
        if (limpio.length <= 1) {
            rut.value = limpio;
            dv.value = '';
            return;
        }
        rut.value = limpio.slice(0, -1);
        dv.value = limpio.slice(-1);
    }

    /* Un RUT provisorio para quien no lo tiene, igual que el botón del maestro. */
    function rutProvisorioEnFicha() {
        const cuerpo = String(990000000 + Math.floor(Math.random() * 899999) + 100000);
        const visible = document.getElementById('f_rut_visible');
        const rut = document.getElementById('f_rut');
        const dv = document.getElementById('f_dv');
        if (visible) visible.value = cuerpo + '-0';
        if (rut) rut.value = cuerpo;
        if (dv) dv.value = '0';
    }

    /*
       EL MAESTRO DE ANEXOS TELEFÓNICOS
       Lo mismo que hace el mapa relacional: el anexo no se escribe a mano, se
       busca en el catálogo y se aprieta. Un anexo está libre cuando nadie lo tiene
       en usuarios.anexo; el de la persona que se está viendo sale como "Actual" y
       los de otra persona quedan bloqueados.
    */
    function buscadorDeAnexos(anexoActual, nombrePersona) {
        const mio = String(nombrePersona || '').trim().toLowerCase();
        const numeroActual = soloNumerosFicha(anexoActual);
        let filas = '';

        /*
           Un anexo está ocupado si lo tiene alguien en el sistema, o si el Excel lo
           marca ocupado, o si el Excel trae a quién está entregado. Antes solo se
           miraba el sistema y salían como disponibles anexos que en el Excel ya
           tenían dueño (por ejemplo "Recepcion Antofagasta").
        */
        let cuentaLibres = 0;
        let cuentaOcupados = 0;

        (anexosMaestro || []).forEach(a => {
            const anexo = valorFicha(a.anexo);
            if (anexo === '') return;

            const quien = valorFicha(a.asignado);
            const enExcel = valorFicha(a.nombre_excel);
            const estadoExcel = valorFicha(a.estado_excel).toUpperCase();
            const esActual = (quien !== '' && quien.toLowerCase() === mio) ||
                             (numeroActual !== '' && soloNumerosFicha(anexo) === numeroActual);

            const ocupado = quien !== '' || enExcel !== '' || estadoExcel === 'OCUPADO';
            /* Un compartido (recepción, puesto) se le puede dar a una persona más:
               no se le quita a nadie. */
            const compartido = Number(a.compartido) === 1;
            /* El de la propia persona siempre se puede apretar: es el suyo. */
            const usable = !ocupado || esActual || compartido;
            if (esActual) { /* no se cuenta ni como libre ni como ocupado */ }
            else if (ocupado) cuentaOcupados++;
            else cuentaLibres++;

            /* Si lo tiene alguien del sistema se dice quién; si no, solo "Ocupado". */
            let porQue;
            if (esActual) porQue = 'es el de esta persona';
            else if (compartido) porQue = 'Compartido' + (quien !== '' ? ' · lo usan ' + quien : (enExcel ? ' · ' + enExcel : ''));
            else if (quien !== '') porQue = 'lo tiene ' + quien;
            else if (ocupado) porQue = 'Ocupado';
            else porQue = 'Disponible';

            const sucursal = valorFicha(a.sucursal);
            const meta = (sucursal ? 'Sucursal: ' + sucursal : 'Sin sucursal') + ' · ' + porQue;
            const etiqueta = esActual ? 'Actual' : (compartido ? 'Compartido' : (usable ? 'Disponible' : 'Ocupado'));
            const buscar = (anexo + ' ' + sucursal + ' ' + quien + ' ' + enExcel + ' ' +
                            (usable ? 'disponible libre' : 'ocupado')).toLowerCase();

            filas += '<button type="button" class="anexo-item ' + (usable ? 'usable' : 'busy') + '"' +
                     ' data-buscar="' + escaparHtml(buscar) + '"' +
                     ' data-anexo="' + escaparHtml(anexo) + '"' +
                     ' data-mac="' + escaparHtml(valorFicha(a.mac)) + '"' +
                     ' data-usable="' + (usable ? '1' : '0') + '"' +
                     ' data-motivo="' + escaparHtml(porQue) + '"' +
                     ' onclick="elegirAnexoDeLaFicha(this)">' +
                     '<span><span class="anexo-title">Anexo ' + escaparHtml(anexo) +
                     (sucursal ? ' · ' + escaparHtml(sucursal) : '') + '</span>' +
                     '<span class="anexo-meta">' + escaparHtml(meta) + '</span></span>' +
                     '<span class="anexo-pill ' + (esActual ? 'actual' : (usable ? 'libre' : 'ocupado')) + '">' +
                     etiqueta + '</span></button>';
        });

        return '<div class="ficha-dato ancho"><div class="anexo-master-box">' +
               '<div class="anexo-master-title"><i class="fas fa-list"></i> Maestro de anexos telefónicos</div>' +
               '<div class="anexo-search-wrap"><i class="fas fa-search"></i>' +
               '<input type="text" id="f_buscarAnexo" class="anexo-search-input" autocomplete="off" ' +
               'placeholder="Buscar anexo, sucursal o persona..." onfocus="abrirListaAnexosFicha()" ' +
               'onclick="abrirListaAnexosFicha()" oninput="filtrarAnexosFicha()">' +
               '</div>' +
               '<div id="f_listaAnexos" class="anexo-results">' +
               (filas || '<div class="anexo-empty">No hay anexos cargados en anexos_maestro. Primero importa el CSV.</div>') +
               '</div>' +
               '<span class="anexo-master-help">En verde los <b>' + cuentaLibres + ' disponibles</b> y en rojo los <b>' +
               cuentaOcupados + ' ocupados</b>, con el nombre de quién lo tiene. Si eliges uno ocupado el sistema pregunta antes ' +
               'se dice quién.</span>' +
               '</div></div>';
    }

    /*
       LA IMPRESORA QUE USA
       Se dibuja aparte porque se vuelve a dibujar al elegir otra del maestro.
       La línea guardada tiene la forma "Sucursal - Ubicación | HH … | IP … | S/N …".
    */
    function pintarImpresoraQueUsa(texto) {
        const caja = document.getElementById('f_impresoraQueUsa');
        if (!caja) return;

        const imp = valorFicha(texto);
        if (imp === '') {
            caja.innerHTML = vacioFicha('Esta persona no tiene impresora asignada. Busca una abajo para asignársela.');
            return;
        }

        const ip = (imp.match(/\b\d{1,3}(?:\.\d{1,3}){3}\b/) || [''])[0];
        const partes = imp.split('|').map(p => p.trim()).filter(Boolean);
        const buscar = (re) => { const p = partes.find(x => re.test(x)); return p ? p.replace(re, '').trim() : ''; };

        caja.innerHTML = grupoFicha('La impresora que usa',
            datoFicha('Dónde está', partes[0] || '') +
            datoFicha('Identificador HH', buscar(/^HH\s*:?/i), {mono: true}) +
            datoFicha('IP', ip, {mono: true}) +
            datoFicha('N° de serie', buscar(/^S\/N\s*:?/i), {mono: true})
        );
    }

    /* La línea con la que se guarda una impresora, igual que la arma el mapa. */
    function lineaDeImpresora(i) {
        const sucursal = valorFicha(i.sucursal);
        const ubicacion = valorFicha(i.ubicacion_fisica);
        let nombre = (sucursal + (ubicacion ? ' - ' + ubicacion : '')).trim();
        if (nombre === '') nombre = 'Impresora';

        const partes = [nombre];
        if (valorFicha(i.hh)) partes.push('HH ' + valorFicha(i.hh));
        if (valorFicha(i.ip)) partes.push('IP ' + valorFicha(i.ip));
        if (valorFicha(i.numero_serie)) partes.push('S/N ' + valorFicha(i.numero_serie));
        return partes.join(' | ');
    }

    /*
       EL BUSCADOR DE IMPRESORAS
       El maestro de impresoras completo: se busca por sucursal, HH, IP o serie y se
       aprieta la que se le quiere dejar a la persona.
    */
    function buscadorDeImpresoras() {
        /* Primero la opción de dejarla sin impresora, así no hace falta un botón
           aparte para quitarla. */
        let filas = '<button type="button" class="anexo-item usable" data-buscar="quitar sin impresora ninguna" ' +
                    'data-linea="" onclick="elegirImpresoraDeLaFicha(this)">' +
                    '<span><span class="anexo-title">Dejarla sin impresora</span>' +
                    '<span class="anexo-meta">Le quita la impresora que tiene asignada</span></span>' +
                    '<span class="anexo-pill busy">Quitar</span></button>';

        (impresorasMaestro || []).forEach(i => {
            const linea = lineaDeImpresora(i);
            const sucursal = valorFicha(i.sucursal);
            const ubicacion = valorFicha(i.ubicacion_fisica);
            const titulo = (sucursal + (ubicacion ? ' - ' + ubicacion : '')).trim() || 'Impresora';
            const meta = [valorFicha(i.hh) ? 'HH ' + valorFicha(i.hh) : '',
                          valorFicha(i.ip) ? 'IP ' + valorFicha(i.ip) : '',
                          valorFicha(i.tipo_uso), valorFicha(i.modelo)].filter(Boolean).join(' · ');
            const buscar = (titulo + ' ' + valorFicha(i.hh) + ' ' + valorFicha(i.ip) + ' ' +
                            valorFicha(i.numero_serie) + ' ' + valorFicha(i.tipo_uso) + ' ' + valorFicha(i.modelo)).toLowerCase();

            filas += '<button type="button" class="anexo-item usable"' +
                     ' data-buscar="' + escaparHtml(buscar) + '"' +
                     ' data-linea="' + escaparHtml(linea) + '"' +
                     ' onclick="elegirImpresoraDeLaFicha(this)">' +
                     '<span><span class="anexo-title">' + escaparHtml(titulo) + '</span>' +
                     '<span class="anexo-meta">' + escaparHtml(meta || 'Sin más datos') + '</span></span>' +
                     '<span class="anexo-pill">Usar</span></button>';
        });

        return '<div class="ficha-dato ancho"><div class="anexo-master-box">' +
               '<div class="anexo-master-title"><i class="fas fa-print"></i> Asignarle otra impresora</div>' +
               '<div class="anexo-search-wrap"><i class="fas fa-search"></i>' +
               '<input type="text" id="f_buscarImpresora" class="anexo-search-input" autocomplete="off" ' +
               'placeholder="Buscar sucursal, HH, IP o número de serie..." onfocus="abrirListaImpresorasFicha()" ' +
               'onclick="abrirListaImpresorasFicha()" oninput="filtrarImpresorasFicha()">' +
               '</div>' +
               '<div id="f_listaImpresoras" class="anexo-results">' +
               (filas || '<div class="anexo-empty">Todavía no hay impresoras cargadas.</div>') +
               '</div>' +
               '<span class="anexo-master-help">Se muestra el maestro de impresoras completo. Al apretar una queda asignada a esta persona y se guarda al apretar Guardar.</span>' +
               '</div></div>';
    }

    function abrirListaImpresorasFicha() {
        const lista = document.getElementById('f_listaImpresoras');
        if (!lista) return;
        lista.querySelectorAll('.anexo-item').forEach(i => { i.style.display = 'grid'; });
        const vacio = lista.querySelector('.anexo-empty.sin-coincidencias');
        if (vacio) vacio.remove();
        lista.classList.add('show');
    }

    function filtrarImpresorasFicha() {
        const lista = document.getElementById('f_listaImpresoras');
        const campo = document.getElementById('f_buscarImpresora');
        if (!lista || !campo) return;

        const q = String(campo.value || '').trim().toLowerCase();
        if (q === '') { abrirListaImpresorasFicha(); return; }

        let visibles = 0;
        lista.querySelectorAll('.anexo-item').forEach(i => {
            const calza = (i.dataset.buscar || '').includes(q);
            i.style.display = calza ? 'grid' : 'none';
            if (calza) visibles++;
        });

        lista.classList.add('show');
        let vacio = lista.querySelector('.anexo-empty.sin-coincidencias');
        if (visibles === 0 && !vacio) {
            vacio = document.createElement('div');
            vacio.className = 'anexo-empty sin-coincidencias';
            vacio.textContent = 'No hay impresoras que calcen con esa búsqueda.';
            lista.appendChild(vacio);
        } else if (visibles > 0 && vacio) {
            vacio.remove();
        }
    }

    /* Se apretó una impresora del maestro: queda escrita en la ficha. La primera
       opción de la lista viene sin línea, o sea le quita la impresora. */
    function elegirImpresoraDeLaFicha(btn) {
        if (!btn) return;

        const linea = btn.dataset.linea || '';
        if (linea === '' && !confirm('¿Dejar a esta persona sin impresora? Se aplica al apretar Guardar cambios.')) return;

        const campo = document.getElementById('f_impresora_asig');
        if (campo) campo.value = linea;
        pintarImpresoraQueUsa(linea);

        const buscador = document.getElementById('f_buscarImpresora');
        if (buscador) buscador.value = '';
        const lista = document.getElementById('f_listaImpresoras');
        if (lista) lista.classList.remove('show');
    }

    /* El servidor sale de una lista fija, como en el maestro de remotos. Si el que
       tiene guardado la persona no estuviera en la lista, se agrega para no
       perderlo. */
    function selectServidorFicha(valor) {
        const v = valorFicha(valor);
        const lista = ['TS', 'TS1', 'TS2', 'TS3', 'TS4', 'TS5', 'TS6', 'TS7'];
        if (v !== '' && !lista.includes(v)) lista.push(v);

        return '<div class="ficha-dato"><label class="rotulo" for="f_servidor">Servidor</label>' +
               '<select class="form-control" name="servidor" id="f_servidor">' +
               '<option value="">— Seleccionar —</option>' +
               lista.map(x => '<option value="' + escaparHtml(x) + '"' + (x === v ? ' selected' : '') + '>' +
                              escaparHtml(x) + '</option>').join('') +
               '</select></div>';
    }

    /*
       EL MAESTRO DE REMOTOS DENTRO DEL PANEL
       El catálogo de usuarios remotos ya creados: se busca por usuario nuevo,
       servidor, IP o persona y se aprieta el que se quiere. El que ya usa otra
       persona igual se puede copiar —así funciona en el mapa relacional: la
       credencial se reutiliza, no se le quita a nadie— pero avisa antes.
    */
    function buscadorDeRemotos(u) {
        const mio = String(u.nombre || '').trim().toLowerCase();
        const usuarioActual = valorFicha(u.usuario_remoto).toLowerCase();
        let filas = '';
        let libres = 0;

        (remotosMaestro || []).forEach(r => {
            const usuario = valorFicha(r.usuario);
            if (usuario === '') return;

            const quien = valorFicha(r.quien);
            const esActual = (quien !== '' && quien.toLowerCase() === mio) ||
                             (usuarioActual !== '' && usuario.toLowerCase() === usuarioActual);
            const libre = quien === '';
            if (libre) libres++;

            const servidor = valorFicha(r.servidor);
            const ip = valorFicha(r.ip);
            const meta = (servidor ? servidor : 'Sin servidor') + ' · ' + (ip ? ip : 'Sin IP') + ' · ' +
                         (esActual ? 'es el de esta persona' : (libre ? 'Disponible' : 'la usa ' + quien));
            const etiqueta = esActual ? 'Actual' : (libre ? 'Usar' : 'La usa otro');
            const buscar = (usuario + ' ' + servidor + ' ' + ip + ' ' + quien + ' ' + valorFicha(r.sucursal) + ' ' +
                            valorFicha(r.tipo_conexion) + ' ' + (libre ? 'libre' : 'ocupado')).toLowerCase();

            filas += '<button type="button" class="anexo-item usable"' +
                     ' data-buscar="' + escaparHtml(buscar) + '"' +
                     ' data-usuario="' + escaparHtml(usuario) + '"' +
                     ' data-servidor="' + escaparHtml(servidor) + '"' +
                     ' data-ip="' + escaparHtml(ip) + '"' +
                     ' data-clave="' + escaparHtml(valorFicha(r.clave_remoto)) + '"' +
                     ' data-cargo="' + escaparHtml(valorFicha(r.tipo_conexion)) + '"' +
                     ' data-quien="' + escaparHtml(esActual ? '' : quien) + '"' +
                     ' onclick="elegirRemotoDeLaFicha(this)">' +
                     '<span><span class="anexo-title">' + escaparHtml(usuario) + '</span>' +
                     '<span class="anexo-meta">' + escaparHtml(meta) + '</span></span>' +
                     '<span class="anexo-pill' + (esActual || libre ? '' : ' busy') + '">' + etiqueta + '</span></button>';
        });

        return '<div class="ficha-dato ancho"><div class="anexo-master-box">' +
               '<div class="anexo-master-title"><i class="fas fa-list"></i> Maestro de remotos · usuario nuevo</div>' +
               '<div class="anexo-search-wrap"><i class="fas fa-search"></i>' +
               '<input type="text" id="f_buscarRemoto" class="anexo-search-input" autocomplete="off" ' +
               'placeholder="Buscar usuario nuevo, servidor, IP o persona..." onfocus="abrirListaRemotosFicha()" ' +
               'onclick="abrirListaRemotosFicha()" oninput="filtrarRemotosFicha()">' +
               '</div>' +
               '<div id="f_listaRemotos" class="anexo-results">' +
               (filas || '<div class="anexo-empty">Todavía no hay remotos creados en el maestro.</div>') +
               '</div>' +
               '<span class="anexo-master-help">Al apretar uno se copian el usuario nuevo, la clave, el servidor y la IP. ' +
               'Hay ' + libres + ' sin nadie asignado. Si el remoto ya lo usa otra persona no se le quita: la credencial se comparte.</span>' +
               '</div></div>';
    }

    function abrirListaRemotosFicha() {
        const lista = document.getElementById('f_listaRemotos');
        if (!lista) return;
        lista.querySelectorAll('.anexo-item').forEach(i => { i.style.display = 'grid'; });
        const vacio = lista.querySelector('.anexo-empty.sin-coincidencias');
        if (vacio) vacio.remove();
        lista.classList.add('show');
    }

    function filtrarRemotosFicha() {
        const lista = document.getElementById('f_listaRemotos');
        const campo = document.getElementById('f_buscarRemoto');
        if (!lista || !campo) return;

        const q = String(campo.value || '').trim().toLowerCase();
        if (q === '') { abrirListaRemotosFicha(); return; }

        let visibles = 0;
        lista.querySelectorAll('.anexo-item').forEach(i => {
            const calza = (i.dataset.buscar || '').includes(q);
            i.style.display = calza ? 'grid' : 'none';
            if (calza) visibles++;
        });

        lista.classList.add('show');
        let vacio = lista.querySelector('.anexo-empty.sin-coincidencias');
        if (visibles === 0 && !vacio) {
            vacio = document.createElement('div');
            vacio.className = 'anexo-empty sin-coincidencias';
            vacio.textContent = 'No hay remotos que calcen con esa búsqueda.';
            lista.appendChild(vacio);
        } else if (visibles > 0 && vacio) {
            vacio.remove();
        }
    }

    /* Se apretó un remoto del catálogo: se copian sus datos a la ficha. */
    function elegirRemotoDeLaFicha(btn) {
        if (!btn) return;

        const quien = String(btn.dataset.quien || '').trim();
        if (quien !== '' && !confirm('Ese remoto lo usa ' + quien + '. No se le va a quitar: la misma credencial queda también para esta persona. ¿Copiarla igual?')) {
            return;
        }

        const poner = (id, v) => { const el = document.getElementById(id); if (el) el.value = v || ''; };
        poner('f_usuario_remoto', btn.dataset.usuario);
        poner('f_clave_remoto', btn.dataset.clave);
        poner('f_ip_remoto', btn.dataset.ip);

        const servidor = document.getElementById('f_servidor');
        if (servidor) servidor.value = calzarOpcion(servidor, btn.dataset.servidor || '');

        /* El cargo solo se completa si está vacío, para no pisar lo que ya tenía. */
        const cargo = document.getElementById('f_licencia_sap');
        if (cargo && String(cargo.value || '').trim() === '') cargo.value = btn.dataset.cargo || '';

        const buscador = document.getElementById('f_buscarRemoto');
        if (buscador) buscador.value = '';
        const lista = document.getElementById('f_listaRemotos');
        if (lista) lista.classList.remove('show');
    }

    function abrirListaAnexosFicha() {
        const lista = document.getElementById('f_listaAnexos');
        if (!lista) return;
        lista.querySelectorAll('.anexo-item').forEach(i => { i.style.display = 'grid'; });
        const vacio = lista.querySelector('.anexo-empty.sin-coincidencias');
        if (vacio) vacio.remove();
        lista.classList.add('show');
    }

    function filtrarAnexosFicha() {
        const lista = document.getElementById('f_listaAnexos');
        const campo = document.getElementById('f_buscarAnexo');
        if (!lista || !campo) return;

        const q = String(campo.value || '').trim().toLowerCase();
        if (q === '') { abrirListaAnexosFicha(); return; }

        let visibles = 0;
        lista.querySelectorAll('.anexo-item').forEach(i => {
            const calza = (i.dataset.buscar || '').includes(q);
            i.style.display = calza ? 'grid' : 'none';
            if (calza) visibles++;
        });

        lista.classList.add('show');
        let vacio = lista.querySelector('.anexo-empty.sin-coincidencias');
        if (visibles === 0 && !vacio) {
            vacio = document.createElement('div');
            vacio.className = 'anexo-empty sin-coincidencias';
            vacio.textContent = 'No hay anexos que calcen con esa búsqueda.';
            lista.appendChild(vacio);
        } else if (visibles > 0 && vacio) {
            vacio.remove();
        }
    }

    /* Se apretó un anexo del catálogo: queda en el campo y, si la MAC está vacía,
       se copia la del anexo. */
    function elegirAnexoDeLaFicha(btn) {
        if (!btn) return;
        /*
           Si el anexo lo tiene otra persona no se bloquea: se avisa de quién es y se
           pregunta si se le pasa a esta. Al guardar, el servidor se lo quita al
           anterior. Es lo mismo que se hace con el PC cuando viene de otra persona.
        */
        if (btn.dataset.usable !== '1') {
            const anexo = btn.dataset.anexo || '';
            const motivo = String(btn.dataset.motivo || '');
            const dueno = motivo.indexOf('lo tiene ') === 0 ? motivo.substring(9) : '';
            const persona = (document.getElementById('nombre')?.value || '').trim() || 'esta persona';

            const pregunta = dueno !== ''
                ? 'El anexo ' + anexo + ' lo tiene ' + dueno + '.\n\n¿Se lo quitas a ' + dueno + ' y se lo pasas a ' + persona + '?'
                : 'El anexo ' + anexo + ' figura ocupado.\n\n¿Se lo asignas igual a ' + persona + '?';
            if (!confirm(pregunta)) return;
        }

        const campo = document.getElementById('f_anexo');
        if (campo) campo.value = btn.dataset.anexo || '';

        const mac = document.getElementById('f_mac_celular');
        if (mac && String(mac.value || '').trim() === '' && String(btn.dataset.mac || '').trim() !== '') {
            mac.value = btn.dataset.mac;
        }

        mostrarQuitarAnexo(true);

        const buscador = document.getElementById('f_buscarAnexo');
        if (buscador) buscador.value = '';
        const lista = document.getElementById('f_listaAnexos');
        if (lista) lista.classList.remove('show');
    }

    /* El botón de quitar solo tiene sentido cuando hay un anexo puesto. */
    function mostrarQuitarAnexo(mostrar) {
        const caja = document.getElementById('f_cajaQuitarAnexo');
        if (caja) caja.style.display = mostrar ? '' : 'none';
    }

    /* Deja el anexo libre para otra persona. Se guarda al apretar Guardar. */
    function quitarAnexoDeLaFicha() {
        if (!confirm('¿Quitar el anexo de esta persona? Se borran el anexo y la MAC del anexo, y queda libre para otro. Se aplica al apretar Guardar.')) return;
        ['f_anexo', 'f_mac_celular'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.value = '';
        });
        mostrarQuitarAnexo(false);
    }

    /* Guardar desde la ficha: usa el mismo aviso de confirmación del maestro. */
    function confirmarGuardarFicha(event) {
        if (!puedeEditarUsuarios) { event.preventDefault(); return false; }

        if (submitPermitido) { submitPermitido = false; return true; }
        event.preventDefault();

        /* Si la MAC es de otra persona hay que decidirlo antes. */
        if (conflictoMacFicha && document.getElementById('f_forzar_reasignar_mac').value !== '1') {
            conflictoMacActual = conflictoMacFicha;
            formularioPendiente = 'ficha';
            abrirMacDuplicada();
            return false;
        }

        const nombre = document.getElementById('f_nombre').value || 'Sin nombre';
        const info = document.getElementById('guardarInfo');
        if (info) info.textContent = nombre + ' · Ficha del usuario';
        formularioPendiente = 'ficha';
        document.getElementById('modalGuardar').style.display = 'flex';
        return false;
    }

    function abrirPestanaFicha(clave) {
        document.querySelectorAll('#fichaPestanas .ficha-pestana').forEach(b => {
            b.classList.toggle('activa', b.dataset.tab === clave);
        });
        document.querySelectorAll('#panelFicha .ficha-panel').forEach(p => {
            p.classList.toggle('abierto', p.dataset.panel === clave);
        });
        const cuerpo = document.querySelector('.panel-ficha-cuerpo');
        if (cuerpo) cuerpo.scrollTop = 0;
        try { localStorage.setItem('fichaPestana', clave); } catch (e) {}
    }

    function abrirFichaUsuario(rut, nombre, sub) {
        const panel = document.getElementById('panelFicha');
        if (!panel) return;

        document.getElementById('fichaIniciales').textContent = inicialesDe(nombre);
        document.getElementById('fichaNombre').textContent = nombre || 'Ficha del usuario';
        document.getElementById('fichaSub').textContent = sub || '';

        panel.classList.add('abierto');
        panel.setAttribute('aria-hidden', 'false');

        const aviso = document.getElementById('fichaCargando');
        if (aviso) aviso.classList.add('visible');

        fetch('usuarios.php?action=ficha_usuario&rut=' + encodeURIComponent(rut))
            .then(r => r.json())
            .then(data => {
                if (aviso) aviso.classList.remove('visible');
                if (!data || !data.ok) {
                    document.getElementById('fichaPanelUsuario').innerHTML = vacioFicha('No se pudo cargar la ficha de esta persona.');
                    return;
                }
                pintarFichaUsuario(data.usuario);
                /* Se abre la última pestaña que se estaba mirando. */
                let ultima = 'usuario';
                try { ultima = localStorage.getItem('fichaPestana') || 'usuario'; } catch (e) {}
                abrirPestanaFicha(ultima);
            })
            .catch(() => {
                if (aviso) aviso.classList.remove('visible');
                document.getElementById('fichaPanelUsuario').innerHTML = vacioFicha('No se pudo cargar la ficha. Revisa la conexión.');
            });
    }

    /*
       Una persona nueva: la misma ficha pero en blanco. Al guardar, como no viaja
       ningún RUT original, el servidor crea el usuario en vez de modificarlo.
    */
    function nuevaFichaUsuario() {
        if (!puedeEditarUsuarios) return;
        const panel = document.getElementById('panelFicha');
        if (!panel) return;

        document.getElementById('fichaIniciales').textContent = '+';
        document.getElementById('fichaNombre').textContent = 'Usuario nuevo';
        document.getElementById('fichaSub').textContent = 'Llena los datos y aprieta Guardar cambios';

        panel.classList.add('abierto');
        panel.setAttribute('aria-hidden', 'false');
        const aviso = document.getElementById('fichaCargando');
        if (aviso) aviso.classList.remove('visible');

        pintarFichaUsuario({ equipos: [] });
        document.getElementById('f_rut_original').value = '';
        abrirPestanaFicha('usuario');

        const primero = document.getElementById('f_rut_visible');
        if (primero) primero.focus();
    }

    function cerrarFichaUsuario() {
        const panel = document.getElementById('panelFicha');
        if (!panel) return;
        panel.classList.remove('abierto');
        panel.setAttribute('aria-hidden', 'true');
    }

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') cerrarFichaUsuario();
    });

    /*
       Qué pasa al apretar una fila: se abre la ficha de esa persona con todo lo
       que tiene asociado. El maestro de la izquierda ya no se muestra, así que
       tampoco se carga: una sola consulta por clic.
    */
    function filaClic(rut) {
        const fila = document.querySelector('#usuariosTable tbody tr[data-rut="' + rut + '"]');
        let nombre = '', sub = '';
        if (fila) {
            nombre = fila.cells[1].textContent.trim();
            const area = fila.cells[3].textContent.trim();
            const sucursal = fila.cells[4].textContent.trim();
            sub = [area, sucursal].filter(t => t && t !== '—').join(' · ');
        }

        /* Con rol soporte la ficha no se entrega (es de solo consulta), así que la
           fila lleva al mapa relacional, que es lo que dice el texto de arriba. */
        if (!puedeEditarUsuarios) {
            abrirMapaUsuario(rut);
            return;
        }

        abrirFichaUsuario(rut, nombre, sub);
    }

    /* =========================================================
       MAESTRO DEL USUARIO
       Al apretar una fila se pide la ficha al servidor y se carga en el
       formulario de la izquierda. La ficha se pide en el momento para no meter
       los 445 registros completos dentro del HTML.
       ========================================================= */
    let maestroCargando = false;

    function textoMaestro(texto) {
        const sub = document.getElementById('maestroSub');
        if (sub) sub.textContent = texto || '';
    }

    /* Marca en el listado la fila que se está editando. */
    function marcarFilaMaestro(rut) {
        document.querySelectorAll('#usuariosTable tbody tr.fila-en-maestro')
            .forEach(tr => tr.classList.remove('fila-en-maestro'));
        if (!rut) return;
        const fila = document.querySelector('#usuariosTable tbody tr[data-rut="' + rut + '"]');
        if (fila) fila.classList.add('fila-en-maestro');
    }

    function nuevoUsuarioMaestro() {
        if (!puedeEditarUsuarios) return;
        limpiarFormulario();
        marcarFilaMaestro('');
        textoMaestro('Usuario nuevo: llena los datos y guarda.');
        const nombre = document.getElementById('nombre');
        if (nombre) nombre.focus();
    }

    function abrirMaestroUsuario(rut) {
        if (!puedeEditarUsuarios) return;

        rut = String(rut || '').trim();
        if (!rut) {
            alert('Este usuario no tiene RUT y no se puede abrir en el maestro.');
            return;
        }
        if (maestroCargando) return;
        maestroCargando = true;

        textoMaestro('Cargando la ficha…');
        marcarFilaMaestro(rut);

        fetch('usuarios.php?action=ficha_usuario&rut=' + encodeURIComponent(rut))
            .then(r => r.json())
            .then(data => {
                maestroCargando = false;
                if (!data || !data.ok) {
                    textoMaestro('No se pudo cargar la ficha.');
                    alert((data && data.msg) ? data.msg : 'No se pudo cargar la ficha del usuario.');
                    return;
                }
                cargarUsuario(data.usuario);
                const u = data.usuario;
                const partes = [u.nombre || 'Sin nombre'];
                if (u.cargo) partes.push(u.cargo);
                if (u.sucursal) partes.push(u.sucursal);
                textoMaestro('Editando: ' + partes.join(' · '));
            })
            .catch(() => {
                maestroCargando = false;
                textoMaestro('No se pudo cargar la ficha.');
                alert('No se pudo cargar la ficha del usuario. Revisa la conexión e intenta de nuevo.');
            });
    }

    function cargarUsuario(u) {
        document.getElementById('rut_original').value = u.rut || '';

        campos.forEach(campo => {
            setValue(campo, u[campo] || '');
        });

        setValue('ip_remoto', u.ip_remoto || u.asignado_3 || '');

        const btnEliminar = document.getElementById('btnEliminarForm');
        if (btnEliminar) btnEliminar.style.display = 'inline-flex';

        actualizarResumenOpcionales();
        setOpcionalesAbierto(tieneOpcionalesConDatos());
        if (typeof aplicarImpresoraOpcional === 'function') aplicarImpresoraOpcional();

        const leftColumn = document.querySelector('.left-column');
        if (leftColumn) leftColumn.scrollTo({ top: 0, behavior: 'smooth' });
        setTimeout(validarMacEnFormulario, 100);
    }

    function limpiarFormulario() {
        const form = document.getElementById('formUsuario');
        form.reset();

        /* Las opciones que se agregaron para el usuario anterior no quedan
           colgando en los desplegables: en blanco se ve solo la lista oficial. */
        form.querySelectorAll('select option[data-agregada="1"]').forEach(o => o.remove());

        document.getElementById('rut_original').value = '';
        document.getElementById('forzar_reasignar_mac').value = '0';
        document.getElementById('bloqueado').value = 'No';
        setValue('ip_remoto', '');
        const pcBox = document.getElementById('pcAsignadoInfo');
        if (pcBox) { pcBox.className = 'pc-card'; pcBox.innerHTML = ''; }
        actualizarResumenOpcionales();
        setOpcionalesAbierto(false);
        if (typeof setImpresoraOpcionalVisible === 'function') setImpresoraOpcionalVisible(false);
        if (typeof actualizarPreviewImpresoraAsignada === 'function') actualizarPreviewImpresoraAsignada();

        const btnEliminar = document.getElementById('btnEliminarForm');
        if (btnEliminar) btnEliminar.style.display = 'none';

        /* El maestro queda en blanco: se saca la marca de la fila del listado. */
        if (typeof marcarFilaMaestro === 'function') marcarFilaMaestro('');
        if (typeof textoMaestro === 'function') textoMaestro('Aprieta una fila del listado para cargarla acá.');
    }

    function confirmarGuardar(event) {
        if (!puedeEditarUsuarios) {
            event.preventDefault();
            return false;
        }

        if (submitPermitido) {
            submitPermitido = false;
            return true;
        }

        event.preventDefault();

        const macActual = document.getElementById('mac_asig').value || '';
        if (macActual && conflictoMacActual && document.getElementById('forzar_reasignar_mac').value !== '1') {
            abrirMacDuplicada();
            return false;
        }

        const nombre = document.getElementById('nombre').value || 'Sin nombre';
        window.sincronizarRutHidden && window.sincronizarRutHidden();
        const rut = document.getElementById('rut_visible') ? document.getElementById('rut_visible').value : (document.getElementById('rut').value || '');
        const dv = document.getElementById('dv').value || '';
        const area = document.getElementById('area').value || '';
        const accion = document.getElementById('rut_original').value ? 'modificar' : 'crear';

        document.getElementById('guardarInfo').textContent =
            `${nombre} · RUT ${rut || 'Sin RUT'} · ${area || 'Sin área'} · Acción: ${accion}`;

        document.getElementById('modalGuardar').style.display = 'flex';
        return false;
    }

    function cerrarGuardar() {
        document.getElementById('modalGuardar').style.display = 'none';
    }

    /* Guardar puede venir del maestro de la izquierda o de la ficha de la
       derecha: se manda el formulario que pidió la confirmación. */
    function guardarConfirmado() {
        if (!puedeEditarUsuarios) return false;
        cerrarGuardar();
        submitPermitido = true;
        const id = formularioPendiente === 'ficha' ? 'formFicha' : 'formUsuario';
        formularioPendiente = 'maestro';
        document.getElementById(id).submit();
    }

    function abrirEliminar(rut, nombre) {
        if (!puedeEditarUsuarios) return false;
        rutEliminarActual = rut;
        document.getElementById('eliminarInfo').textContent = `${nombre || 'Sin nombre'} · RUT ${rut}`;
        document.getElementById('linkEliminar').href = `usuarios.php?eliminar_rut=${encodeURIComponent(rut)}`;
        document.getElementById('modalEliminar').style.display = 'flex';
    }

    /* Eliminar desde la ficha: usa el mismo aviso de confirmación de siempre. */
    function eliminarDesdeLaFicha() {
        if (!puedeEditarUsuarios) return false;
        const rut = document.getElementById('f_rut_original').value;
        const nombre = document.getElementById('f_nombre') ? document.getElementById('f_nombre').value : '';

        if (!rut) {
            alert('Esta persona todavía no está guardada, así que no hay nada que eliminar.');
            return;
        }
        abrirEliminar(rut, nombre || 'Sin nombre');
    }

    function confirmarEliminarDesdeForm() {
        if (!puedeEditarUsuarios) return false;
        const rut = document.getElementById('rut_original').value || document.getElementById('rut').value;
        const nombre = document.getElementById('nombre').value || 'Sin nombre';

        if (!rut) {
            alert('Primero selecciona un usuario para eliminar.');
            return;
        }

        abrirEliminar(rut, nombre);
    }

    function cerrarEliminar() {
        document.getElementById('modalEliminar').style.display = 'none';
    }

    function limpiarFiltros() {
        document.getElementById('globalSearch').value = '';
        document.getElementById('filterArea').value = '';
        document.getElementById('filterSucursal').value = '';
        filterUsers();
    }

    function filterUsers() {
        const q = (document.getElementById('globalSearch').value || '').toLowerCase().trim();
        const area = (document.getElementById('filterArea').value || '').toLowerCase().trim();
        const sucursal = (document.getElementById('filterSucursal').value || '').toLowerCase().trim();
        document.querySelectorAll('#usuariosTable tbody tr').forEach(row => {
            const txt = row.dataset.search || '';
            const rowArea = row.dataset.area || '';
            const rowSucursal = row.dataset.sucursal || '';
            const okSearch = !q || txt.includes(q);
            const okArea = !area || rowArea === area;
            const okSucursal = !sucursal || rowSucursal === sucursal;

            row.style.display = (okSearch && okArea && okSucursal) ? '' : 'none';
        });
    }

    function copiarTexto(event, texto, icono) {
        event.preventDefault();
        event.stopPropagation();

        function feedback() {
            if (!icono) return;
            icono.classList.remove('fa-copy');
            icono.classList.add('fa-check', 'copied');

            setTimeout(() => {
                icono.classList.remove('fa-check', 'copied');
                icono.classList.add('fa-copy');
            }, 850);
        }

        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(texto).then(feedback).catch(() => fallbackCopy(texto, feedback));
        } else {
            fallbackCopy(texto, feedback);
        }
    }

    function fallbackCopy(texto, callback) {
        const temp = document.createElement('textarea');
        temp.value = texto;
        temp.setAttribute('readonly', '');
        temp.style.position = 'fixed';
        temp.style.left = '-9999px';
        document.body.appendChild(temp);
        temp.select();

        try {
            document.execCommand('copy');
            if (callback) callback();
        } catch (e) {
            alert('No se pudo copiar. Copia manualmente: ' + texto);
        }

        document.body.removeChild(temp);
    }

    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            cerrarGuardar();
            cerrarEliminar();
        }
    });
</script>

<?php /* Acá vivía un bloque "Compatibilidad área como select" que, después de que
         cargarUsuario dejaba el área puesta, la volvía a escribir cruda con
         area.value = u.area. En un <select> eso deja el campo VACÍO cuando el
         valor no calza letra por letra con una opción: "Facturación" con tilde
         contra la opción "Facturacion" salía en blanco y guardar borraba el área.
         Se eliminó: setValue() ya resuelve los select con calzarOpcion(). */ ?>


<script>
/* =========================================================
   Teléfono opcional:
   - Oculto si todos los campos están vacíos.
   - Visible si el usuario ya tiene algún dato.
   ========================================================= */
(function(){
    const phoneFields = [
        'celular',
        'modelo_celular',
        'fecha_entrega_celular',
        'numero_fijo',
        'anexo',
        'modelo_telefono_fijo'
    ];

    function byNameOrId(name) {
        return document.querySelector('[name="' + name + '"]') || document.getElementById(name);
    }

    window.tieneTelefonoOpcional = function() {
        return phoneFields.some(function(name) {
            const el = byNameOrId(name);
            return el && String(el.value || '').trim() !== '';
        });
    };

    window.setTelefonoOpcionalVisible = function(show) {
        const box = document.getElementById('telefonoOptionalContent');
        const btn = document.getElementById('toggleTelefonoBtn');
        const sub = document.getElementById('telefonoOptionalSub');

        if (!box || !btn) return;

        box.classList.toggle('is-hidden', !show);

        btn.innerHTML = show
            ? '<i class="fas fa-minus"></i> Ocultar'
            : '<i class="fas fa-plus"></i> Teléfono';

        if (sub) {
            sub.textContent = show
                ? 'Completa celular, fijo o anexo.'
                : 'Oculto si no tiene teléfono.';
        }
    };

    window.toggleTelefonoOpcional = function() {
        const box = document.getElementById('telefonoOptionalContent');
        const visible = box && !box.classList.contains('is-hidden');
        window.setTelefonoOpcionalVisible(!visible);
    };

    function aplicarTelefonoOpcional() {
        window.setTelefonoOpcionalVisible(window.tieneTelefonoOpcional());
    }

    // Al cargar la página.
    document.addEventListener('DOMContentLoaded', aplicarTelefonoOpcional);

    // Si el sistema usa cargarUsuario(), re-aplicamos después de cargar un usuario.
    const oldCargarUsuario = window.cargarUsuario;
    if (typeof oldCargarUsuario === 'function') {
        window.cargarUsuario = function() {
            const r = oldCargarUsuario.apply(this, arguments);
            setTimeout(aplicarTelefonoOpcional, 50);
            return r;
        };
    }

    // Si el sistema usa limpiarFormulario(), al limpiar se oculta.
    const oldLimpiarFormulario = window.limpiarFormulario;
    if (typeof oldLimpiarFormulario === 'function') {
        window.limpiarFormulario = function() {
            const r = oldLimpiarFormulario.apply(this, arguments);
            setTimeout(function(){ window.setTelefonoOpcionalVisible(false); }, 50);
            return r;
        };
    }
})();
</script>


<script>
/* =========================================================
   RUT en formato chileno:
   - El usuario escribe números/K.
   - Se muestra 11.111.111-1.
   - Se guarda separado en hidden: rut = 11111111, dv = 1.
   ========================================================= */
(function(){
    function limpiarRutInput(value) {
        return String(value || '')
            .toUpperCase()
            .replace(/[^0-9K]/g, '');
    }

    function formatearRutCompleto(value) {
        const clean = limpiarRutInput(value);
        if (clean.length <= 1) return clean;

        const dv = clean.slice(-1);
        let cuerpo = clean.slice(0, -1);

        cuerpo = cuerpo.replace(/\B(?=(\d{3})+(?!\d))/g, '.');

        return cuerpo + '-' + dv;
    }

    function partirRut(value) {
        const clean = limpiarRutInput(value);
        if (clean.length <= 1) {
            return { rut: clean, dv: '' };
        }

        return {
            rut: clean.slice(0, -1),
            dv: clean.slice(-1)
        };
    }

    window.sincronizarRutHidden = function() {
        const visible = document.getElementById('rut_visible');
        const rut = document.getElementById('rut');
        const dv = document.getElementById('dv');

        if (!visible || !rut || !dv) return;

        const partes = partirRut(visible.value);
        rut.value = partes.rut;
        dv.value = partes.dv;
        visible.value = formatearRutCompleto(visible.value);
    };

    window.actualizarRutVisibleDesdeHidden = function() {
        const visible = document.getElementById('rut_visible');
        const rut = document.getElementById('rut');
        const dv = document.getElementById('dv');

        if (!visible || !rut || !dv) return;

        const completo = String(rut.value || '') + String(dv.value || '');
        visible.value = completo ? formatearRutCompleto(completo) : '';
    };

    window.generarRutProvisorioCliente = function() {
        const visible = document.getElementById('rut_visible');
        const rut = document.getElementById('rut');
        const dv = document.getElementById('dv');

        const base = 990000000;
        const random = Math.floor(Math.random() * 899999) + 100000;
        const cuerpo = String(base + random);
        const dvProv = '0';

        if (visible) visible.value = formatearRutCompleto(cuerpo + dvProv);
        if (rut) rut.value = cuerpo;
        if (dv) dv.value = dvProv;
    };

    document.addEventListener('DOMContentLoaded', function(){
        const visible = document.getElementById('rut_visible');
        if (!visible) return;

        visible.addEventListener('input', window.sincronizarRutHidden);
        visible.addEventListener('blur', window.sincronizarRutHidden);

        const form = document.getElementById('formUsuario');
        if (form) {
            form.addEventListener('submit', window.sincronizarRutHidden);
        }

        window.actualizarRutVisibleDesdeHidden();
    });

    const oldSetValue = window.setValue;
    if (typeof oldSetValue === 'function') {
        window.setValue = function(id, value) {
            oldSetValue(id, value);
            if (id === 'rut' || id === 'dv') {
                setTimeout(window.actualizarRutVisibleDesdeHidden, 10);
            }
        };
    }

    const oldCargarUsuario = window.cargarUsuario;
    if (typeof oldCargarUsuario === 'function') {
        window.cargarUsuario = function(u) {
            const r = oldCargarUsuario.apply(this, arguments);
            setTimeout(window.actualizarRutVisibleDesdeHidden, 30);
            return r;
        };
    }

    const oldLimpiarFormulario = window.limpiarFormulario;
    if (typeof oldLimpiarFormulario === 'function') {
        window.limpiarFormulario = function() {
            const r = oldLimpiarFormulario.apply(this, arguments);
            const visible = document.getElementById('rut_visible');
            const rut = document.getElementById('rut');
            const dv = document.getElementById('dv');
            if (visible) visible.value = '';
            if (rut) rut.value = '';
            if (dv) dv.value = '';
            return r;
        };
    }
})();
</script>


<script>
/* =========================================================
   OPCIONALES CORREGIDOS
   - Teléfono abre solo si tiene datos.
   - PC abre solo si tiene datos reales.
   - SAP mantiene la misma lógica: si tiene datos se abre.
   ========================================================= */
(function(){
    const phoneFields = [
        'celular',
        'modelo_celular',
        'fecha_entrega_celular',
        'numero_fijo',
        'anexo',
        'modelo_telefono_fijo'
    ];

    const pcFields = [
        'mac_asig',
        'nombre_equipo',
        'windows',
        'tipo_equipo',
        'procesador',
        'memoria'
    ];

    function el(id) {
        return document.getElementById(id);
    }

    function valorReal(id) {
        const input = el(id);
        if (!input) return '';

        const v = String(input.value || '').trim();
        const normal = v.toUpperCase().replace(/\s+/g, '');

        if (['SINPC', 'N/A', 'NA', 'NULL', '-', '—', ''].includes(normal)) return '';

        return v;
    }

    function tieneDatos(fields) {
        return fields.some(id => valorReal(id) !== '');
    }

    window.tieneTelefonoOpcional = function() {
        return tieneDatos(phoneFields);
    };

    window.tienePcOpcional = function() {
        return tieneDatos(pcFields);
    };

    window.setTelefonoOpcionalVisible = function(show) {
        const box = el('telefonoOptionalContent');
        const btn = el('toggleTelefonoBtn');
        const sub = el('telefonoOptionalSub');
        if (!box || !btn) return;

        box.classList.toggle('collapsed', !show);
        box.classList.remove('is-hidden');
        btn.classList.toggle('open', show);

        btn.innerHTML = show
            ? '<i class="fas fa-minus"></i> Ocultar'
            : '<i class="fas fa-plus"></i> Teléfono';

        if (sub) {
            sub.textContent = show
                ? 'Completa celular, fijo o anexo.'
                : 'Oculto si no tiene teléfono.';
        }
    };

    window.toggleTelefonoOpcional = function() {
        const box = el('telefonoOptionalContent');
        const abierto = box && !box.classList.contains('collapsed');
        window.setTelefonoOpcionalVisible(!abierto);
    };

    window.setPcOpcionalVisible = function(show) {
        const box = el('pcOptionalContent');
        const btn = el('btnTogglePc');
        const sub = el('pcOptionalSub');
        if (!box || !btn) return;

        box.classList.toggle('collapsed', !show);
        btn.classList.toggle('open', show);

        btn.innerHTML = show
            ? '<i class="fas fa-minus"></i> Ocultar'
            : '<i class="fas fa-plus"></i> Agregar PC';

        if (sub) {
            sub.textContent = show
                ? 'Completa MAC, nombre equipo y datos del PC.'
                : 'Oculto si no tiene PC.';
        }
    };

    window.togglePcOpcional = function() {
        const box = el('pcOptionalContent');
        const abierto = box && !box.classList.contains('collapsed');
        window.setPcOpcionalVisible(!abierto);
    };

    window.aplicarOpcionalesVisibles = function() {
        window.setTelefonoOpcionalVisible(window.tieneTelefonoOpcional());
        window.setPcOpcionalVisible(window.tienePcOpcional());

        if (typeof actualizarResumenOpcionales === 'function') {
            actualizarResumenOpcionales();
        }

        if (typeof setOpcionalesAbierto === 'function' && typeof tieneOpcionalesConDatos === 'function') {
            setOpcionalesAbierto(tieneOpcionalesConDatos());
        }
    };

    document.addEventListener('DOMContentLoaded', function(){
        setTimeout(window.aplicarOpcionalesVisibles, 120);
    });

    const cargarOriginal = window.cargarUsuario;
    if (typeof cargarOriginal === 'function' && !cargarOriginal.__opcionalesFinal) {
        const nuevaCarga = function() {
            const r = cargarOriginal.apply(this, arguments);
            setTimeout(window.aplicarOpcionalesVisibles, 180);
            return r;
        };
        nuevaCarga.__opcionalesFinal = true;
        window.cargarUsuario = nuevaCarga;
    }

    const limpiarOriginal = window.limpiarFormulario;
    if (typeof limpiarOriginal === 'function' && !limpiarOriginal.__opcionalesFinal) {
        const nuevaLimpieza = function() {
            const r = limpiarOriginal.apply(this, arguments);
            setTimeout(function(){
                window.setTelefonoOpcionalVisible(false);
                window.setPcOpcionalVisible(false);
                if (typeof setOpcionalesAbierto === 'function') {
                    setOpcionalesAbierto(false);
                }
            }, 80);
            return r;
        };
        nuevaLimpieza.__opcionalesFinal = true;
        window.limpiarFormulario = nuevaLimpieza;
    }
})();
</script>


<script>
/* =========================================================
   IMPRESORA ASIGNADA EN USUARIOS
   - Se abre sola si el usuario tiene impresora_asig.
   - Muestra resumen limpio.
   - Permite abrir la IP y copiar el dato completo.
   ========================================================= */
(function(){
    function el(id) {
        return document.getElementById(id);
    }

    function valorImpresora() {
        const input = el('impresora_asig');
        return input ? String(input.value || '').trim() : '';
    }

    function extraerIp(texto) {
        const match = String(texto || '').match(/\b(?:\d{1,3}\.){3}\d{1,3}\b/);
        return match ? match[0] : '';
    }

    function separarPartes(texto) {
        return String(texto || '')
            .split('|')
            .map(x => x.trim())
            .filter(Boolean);
    }

    window.tieneImpresoraOpcional = function() {
        const v = valorImpresora();
        const normal = v.toUpperCase().replace(/\s+/g, '');
        return v !== '' && !['NULL', 'N/A', 'NA', '-', '—', 'SINIMPRESORA'].includes(normal);
    };

    window.setImpresoraOpcionalVisible = function(show) {
        const box = el('impresoraOptionalContent');
        const btn = el('toggleImpresoraBtn');
        const sub = el('impresoraOptionalSub');

        if (!box || !btn) return;

        box.classList.toggle('collapsed', !show);
        btn.classList.toggle('open', show);

        btn.innerHTML = show
            ? '<i class="fas fa-minus"></i> Ocultar'
            : '<i class="fas fa-plus"></i> Impresora';

        if (sub) {
            sub.textContent = show
                ? 'Impresora asociada al usuario.'
                : 'Oculto si no tiene impresora.';
        }

        if (show) actualizarPreviewImpresoraAsignada();
    };

    window.toggleImpresoraOpcional = function() {
        const box = el('impresoraOptionalContent');
        const abierto = box && !box.classList.contains('collapsed');
        window.setImpresoraOpcionalVisible(!abierto);
    };

    window.actualizarPreviewImpresoraAsignada = function() {
        const preview = el('impresoraAsignadaPreview');
        const previewText = el('impresoraAsignadaPreviewText');
        const btnIp = el('btnAbrirIpImpresora');

        if (!preview || !previewText) return;

        const valor = valorImpresora();

        if (!valor) {
            preview.style.display = 'none';
            if (btnIp) btnIp.style.display = 'none';
            return;
        }

        const partes = separarPartes(valor);
        const ip = extraerIp(valor);

        previewText.innerHTML = partes.length
            ? partes.map(p => '<div>' + escapeHtml(p) + '</div>').join('')
            : '<div>' + escapeHtml(valor) + '</div>';

        preview.style.display = 'block';

        if (btnIp) {
            btnIp.style.display = ip ? 'inline-flex' : 'none';
            btnIp.dataset.ip = ip;
        }
    };

    window.abrirIpImpresoraAsignada = function() {
        const btn = el('btnAbrirIpImpresora');
        const ip = btn ? btn.dataset.ip : extraerIp(valorImpresora());

        if (!ip) {
            alert('No se encontró una IP válida en la impresora asignada.');
            return;
        }

        window.open('http://' + ip + '/web/guest/es/websys/webArch/mainFrame.cgi', '_blank');
    };

    window.copiarImpresoraAsignada = function(event) {
        if (event) {
            event.preventDefault();
            event.stopPropagation();
        }

        const valor = valorImpresora();

        if (!valor) {
            alert('No hay impresora asignada para copiar.');
            return;
        }

        if (typeof copiarTexto === 'function') {
            copiarTexto(event || new Event('click'), valor, null);
            return;
        }

        const temp = document.createElement('textarea');
        temp.value = valor;
        document.body.appendChild(temp);
        temp.select();
        document.execCommand('copy');
        document.body.removeChild(temp);
    };

    window.aplicarImpresoraOpcional = function() {
        window.setImpresoraOpcionalVisible(window.tieneImpresoraOpcional());
        window.actualizarPreviewImpresoraAsignada();
    };

    document.addEventListener('input', function(e) {
        if (e.target && e.target.id === 'impresora_asig') {
            actualizarPreviewImpresoraAsignada();
        }
    });

    document.addEventListener('DOMContentLoaded', function(){
        setTimeout(window.aplicarImpresoraOpcional, 120);
    });

    const cargarOriginal = window.cargarUsuario;
    if (typeof cargarOriginal === 'function' && !cargarOriginal.__impresoraAsignada) {
        const nuevaCarga = function() {
            const r = cargarOriginal.apply(this, arguments);
            setTimeout(window.aplicarImpresoraOpcional, 180);
            return r;
        };
        nuevaCarga.__impresoraAsignada = true;
        window.cargarUsuario = nuevaCarga;
    }

    const limpiarOriginal = window.limpiarFormulario;
    if (typeof limpiarOriginal === 'function' && !limpiarOriginal.__impresoraAsignada) {
        const nuevaLimpieza = function() {
            const r = limpiarOriginal.apply(this, arguments);
            setTimeout(function(){
                window.setImpresoraOpcionalVisible(false);
                window.actualizarPreviewImpresoraAsignada();
            }, 80);
            return r;
        };
        nuevaLimpieza.__impresoraAsignada = true;
        window.limpiarFormulario = nuevaLimpieza;
    }
})();
</script>


<script>
/* =========================================================
   AUTOCARGA AL VENIR DESDE MAPA RELACIONAL
   Si URL trae ?rut=...&buscar=..., filtra la lista y carga
   el usuario directamente en el CRUD izquierdo.
   ========================================================= */
(function(){
    const usuarioAutoMapa = <?= json_encode($usuario_auto_mapa, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const buscarAutoMapa = <?= json_encode($buscar_auto_usuario, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

    function cargarAutomaticoDesdeMapa() {
        if (!usuarioAutoMapa) return;

        const buscador = document.getElementById('globalSearch');
        if (buscador) {
            buscador.value = usuarioAutoMapa.nombre || buscarAutoMapa || '';
        }

        if (typeof filterUsers === 'function') {
            filterUsers();
        }

        setTimeout(function(){
            if (typeof cargarUsuario === 'function') {
                cargarUsuario(usuarioAutoMapa);
            }
        }, 180);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', cargarAutomaticoDesdeMapa);
    } else {
        cargarAutomaticoDesdeMapa();
    }
})();
</script>

</body>
</html>

