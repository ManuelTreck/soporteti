<?php
require_once __DIR__ . '/conexion.php';
/* La página va con el menú del sistema, así que pide sesión como las demás. */
require_once __DIR__ . '/auth.php';

function firmas_normalizar($valor) {
    $valor = trim((string)$valor);
    $valor = preg_replace('/\s+/', ' ', $valor);
    return $valor;
}

$colaboradores = [];

$sqlUsuarios = "
    SELECT
        nombre,
        cargo,
        area,
        sucursal,
        correo,
        celular,
        anexo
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
";

try {
    if (isset($pdo) && $pdo instanceof PDO) {
        $stmt = $pdo->query($sqlUsuarios);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } elseif (isset($conn) && $conn instanceof mysqli) {
        $res = $conn->query($sqlUsuarios);
        $rows = [];
        while ($res && $row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
    } elseif (isset($conexion) && $conexion instanceof mysqli) {
        $res = $conexion->query($sqlUsuarios);
        $rows = [];
        while ($res && $row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
    } elseif (isset($mysqli) && $mysqli instanceof mysqli) {
        $res = $mysqli->query($sqlUsuarios);
        $rows = [];
        while ($res && $row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
    } else {
        $rows = [];
    }

    $n = 1;
    foreach ($rows as $row) {
        $colaboradores[] = [
            'id' => $n++,
            'Nombre' => firmas_normalizar($row['nombre'] ?? ''),
            'Cargo' => firmas_normalizar($row['cargo'] ?? ''),
            'Area' => firmas_normalizar($row['area'] ?? ''),
            'Sucursal' => firmas_normalizar($row['sucursal'] ?? ''),
            'Email' => strtolower(firmas_normalizar($row['correo'] ?? '')),
            'Celular' => firmas_normalizar($row['celular'] ?? ''),
            'Anexo' => firmas_normalizar($row['anexo'] ?? '')
        ];
    }
} catch (Throwable $e) {
    $colaboradores = [];
}

$sucursales = [
    ["Sucursal" => "Arica", "Direccion Instalacion" => "Santa Maria N° 1115", "Ciudad" => "Arica - Chile"],
    ["Sucursal" => "Iquique", "Direccion Instalacion" => "Amunategui N° 65", "Ciudad" => "Iquique - Chile"],
    ["Sucursal" => "Calama", "Direccion Instalacion" => "Aconcagua N°2690", "Ciudad" => "Calama - Chile"],
    ["Sucursal" => "Antofagasta", "Direccion Instalacion" => "Acantatita 424", "Ciudad" => "Antofagasta - Chile"],
    ["Sucursal" => "Copiapo", "Direccion Instalacion" => "Av. Panamericana Acceso Sur N° 200 local A-15", "Ciudad" => "Copiapo - Chile"],
    ["Sucursal" => "Salamanca", "Direccion Instalacion" => "Blas Vial N° 100", "Ciudad" => "Salamanca - Chile"],
    ["Sucursal" => "La Serena", "Direccion Instalacion" => "El Trapiche N° 1221, Barrio Industrial", "Ciudad" => "Coquimbo - Chile"],
    ["Sucursal" => "Los Andes", "Direccion Instalacion" => "Av. Circunvalación Juan Pablo II N° 601", "Ciudad" => "Los Andes - Chile"],
    ["Sucursal" => "Viña Del Mar", "Direccion Instalacion" => "Limache N° 3132, Sector El Salto", "Ciudad" => "Viña del Mar - Chile"],
    ["Sucursal" => "Rancagua", "Direccion Instalacion" => "Av. Cachapoal N° 1179, Sito 21-B", "Ciudad" => "Rancagua - Chile"],
    ["Sucursal" => "Talca", "Direccion Instalacion" => "Siete Oriente N° 1599", "Ciudad" => "Talca - Chile"],
    ["Sucursal" => "Concepcion", "Direccion Instalacion" => "Av. Comodoro Parraguez N° 3054", "Ciudad" => "Concepcion - Chile"],
    ["Sucursal" => "Los Angeles", "Direccion Instalacion" => "Av. Las Industrias N° 10445, Local 4", "Ciudad" => "Los Angeles - Chile"],
    ["Sucursal" => "Temuco", "Direccion Instalacion" => "Av. Las Rosas 104, Población Imperial", "Ciudad" => "Temuco - Chile"],
    ["Sucursal" => "Puerto Montt", "Direccion Instalacion" => "Palermo N° 2011, Bodega 9", "Ciudad" => "Puerto Montt - Chile"],
    ["Sucursal" => "Punta Arenas", "Direccion Instalacion" => "Av. Enrique Abello N° 01249", "Ciudad" => "Punta Arenas - Chile"],
    ["Sucursal" => "Valle Grande", "Direccion Instalacion" => "Av. El Roble 970 Bodega10/11, Lampa", "Ciudad" => "Santiago - Chile"],
    ["Sucursal" => "Quilicura", "Direccion Instalacion" => "Av. El Roble 970 Bodega3, Lampa", "Ciudad" => "Santiago - Chile"],
    ["Sucursal" => "Santa Rosa", "Direccion Instalacion" => "Av. Santa Rosa 5220, San Joaquín", "Ciudad" => "Santiago - Chile"],
    ["Sucursal" => "PERU", "Direccion Instalacion" => "Av. Manuel Olguín 211, Of 903", "Ciudad" => "Lima - Perú"]
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Firmas Treck</title>
    <link rel="stylesheet" href="stylesheet.css">
    <?php /* Los iconos del menú de la izquierda: sin esto salía solo el texto y el
             menú se veía distinto al del resto del sistema. */ ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root {
            --negro:#000; --blanco:#fff; --gris-claro:#EAEAEA; --gris-oscuro:#585858;
            --amarillo:#FCD700; --ink:#333; --paper-canvas:#fff; --paper-card:#1a1a1a;
            --paper-elevated:#262626; --paper-overlay:#333; --stamp:#FCD700;
            --stamp-muted:rgba(252,215,0,.15); --divider:rgba(255,255,255,.15);
        }
        body {
            font-family:'Akhand','Segoe UI',system-ui,-apple-system,sans-serif;
            background:var(--paper-canvas); margin:0; padding:20px; display:flex;
            flex-direction:row; align-items:flex-start; user-select:none; overflow-x:hidden;
            color:var(--ink); gap:20px;
        }
        .panel-firma {
            width:260px; min-width:260px; background:rgba(0,0,0,.85);
            border-radius:10px; border:1px solid rgba(255,255,255,.1); padding:16px;
            max-height:90vh; overflow:auto; position:sticky; top:20px;
            box-shadow:0 4px 20px rgba(0,0,0,.15);
        }
        .panel-firma h3 {
            margin:0 0 12px 0; font-size:10px; color:var(--gris-claro);
            text-transform:uppercase; letter-spacing:1.2px; font-weight:700;
            padding-bottom:8px; border-bottom:1px solid var(--gris-oscuro);
            display:flex; align-items:center; gap:8px;
        }
        .panel-firma h3::before { content:''; width:3px; height:10px; background:var(--amarillo); border-radius:2px; }
        .sidebar-search,.sucursal-select {
            width:100%; padding:10px 14px; border:1px solid rgba(255,255,255,.12);
            border-radius:10px; background:rgba(0,0,0,.4); color:var(--blanco);
            font-size:12px; margin-bottom:10px; font-family:inherit; box-sizing:border-box;
        }
        .sidebar-search:focus,.sucursal-select:focus {
            outline:none; border-color:var(--amarillo); background:var(--paper-elevated);
            box-shadow:0 0 0 3px rgba(252,215,0,.15);
        }
        .sidebar-search::placeholder { color:#666; }
        .sucursal-select option { background:#000; color:#fff; }
        .colaborador-list { max-height:280px; overflow-y:auto; padding-right:4px; }
        .colaborador-item {
            padding:12px 14px; border-radius:10px; cursor:pointer; font-size:13px;
            transition:.2s; margin-bottom:6px; background:transparent; color:#fff;
        }
        .colaborador-item:hover { background:rgba(255,255,255,.08); transform:translateX(4px); }
        .colaborador-item.selected { background:var(--paper-overlay); border-left:3px solid var(--amarillo); padding-left:11px; }
        .colaborador-item .cargo { font-size:11px; color:#aaa; margin-top:4px; }
        .colaborador-item.selected .cargo { color:var(--amarillo); }
        .empty-box { padding:12px; color:#777; font-size:12px; }
        .mini-btn {
            width:100%; padding:10px 14px; border-radius:10px; border:0; cursor:pointer;
            background:var(--amarillo); color:#000; font-weight:800; font-family:inherit;
            margin-top:8px; text-decoration:none; display:block; text-align:center; box-sizing:border-box;
        }
        .zona-firma { flex:1; display:flex; flex-direction:column; align-items:center; }
        .toolbar {
            position:sticky; top:10px; z-index:1000; background:#000; padding:12px 24px;
            border-radius:14px; box-shadow:0 8px 32px -8px rgba(0,0,0,.5);
            display:flex; gap:20px; align-items:center; justify-content:center;
        }
        .toolbar-logo { height:38px; width:auto; padding:4px 8px; background:rgba(255,255,255,.03); border-radius:8px; }
        .btn {
            background:var(--paper-card); color:#fff; border:1px solid var(--gris-oscuro);
            padding:10px 20px; border-radius:10px; cursor:pointer; font-weight:600;
            font-size:13px; display:flex; align-items:center; gap:8px; font-family:inherit;
        }
        .btn-primary { background:var(--amarillo); color:#000; border:0; box-shadow:0 4px 16px -2px rgba(252,215,0,.4); }
        .btn-inicio { background:#111; color:var(--amarillo); border:1px solid var(--amarillo); text-decoration:none; }
        .btn-inicio:hover { background:#000; transform:translateY(-1px); }
        #workspace-wrapper { width:100%; display:flex; justify-content:center; margin:24px 0; }
        #workspace-container {
            position:relative; box-shadow:0 20px 50px -12px rgba(0,0,0,.7);
            display:block; width:90vw; max-width:800px; line-height:0; background:#000;
            border-radius:12px; overflow:hidden; container-type:inline-size;
        }
        #targetImage { width:100%; height:auto; pointer-events:none; display:block; object-fit:contain; }
        .overlay-icon { position:absolute; pointer-events:auto; z-index:20; }
        #overlayIcon1 { top:56%; left:28%; width:1.85%; height:auto; display:none; }
        #overlayIcon2 { top:56%; left:42%; width:1.85%; height:auto; display:none; }
        #overlayIcon3 { top:72%; left:28%; width:1.85%; height:auto; display:none; }
        .text-box {
            position:absolute; transform:translateY(-50%); cursor:pointer; min-width:20px;
            text-align:left; white-space:normal; font-family:'Akhand',system-ui,sans-serif;
            font-weight:normal; line-height:1.3; padding:6px 10px; border:1px dashed transparent;
            border-radius:6px; color:#fff!important; text-shadow:.06em 0 0 #000,-.06em 0 0 #000,0 .06em 0 #000,0 -.06em 0 #000;
            user-select:none; z-index:10;
        }
        .text-box:hover,.text-box.selected { border-color:var(--stamp); background:var(--stamp-muted); z-index:60; }
        .text-box.is-editing { cursor:text; background:rgba(0,0,0,.9); outline:none; border-color:var(--stamp); z-index:100; user-select:text; }
        #campo1 { font-weight:600; }
        #toast {
            position:fixed; bottom:24px; left:50%; transform:translateX(-50%) translateY(100px);
            background:var(--amarillo); color:#000; padding:14px 32px; border-radius:50px;
            font-size:14px; font-weight:600; opacity:0; transition:.35s; pointer-events:none; z-index:2000;
        }
        #toast.show { transform:translateX(-50%) translateY(0); opacity:1; }
        @media (max-width:900px) { body{flex-direction:column;} .panel-firma{width:100%;max-height:none;position:static;} }

        /*
           EL MENÚ DEL SISTEMA
           Esta página ahora va con el mismo menú de la izquierda que el resto, así
           que el contenido se corre 240 px: el panel de edición y la firma quedan a
           la derecha del menú. En pantallas chicas el menú se esconde solo y el
           contenido vuelve a ocupar todo el ancho.
        */
        body { margin-left:240px; }
    </style>
</head>
<body>

<?php include __DIR__ . '/sidebar.php'; ?>

<div class="panel-firma">
    <h3>Colaboradores</h3>
    <input type="text" class="sidebar-search" id="searchInput" placeholder="Buscar por nombre...">
    <div class="colaborador-list" id="colaboradorList"></div>

    <a class="mini-btn" href="usuarios.php?nuevo=1">+ Crear usuario</a>

    <h3 style="margin-top:24px;">Editar Campos</h3>
    <div style="margin-top:10px; background:rgba(255,255,255,.02); padding:12px; border-radius:10px; border:1px solid rgba(255,255,255,.05);">
        <?php /* El nombre va primero porque es lo que mas se cambia: hay cuentas que
                 son de una bodega o de una recepcion, y la firma tiene que llevar el
                 nombre de la persona que la usa. */ ?>
        <label style="font-size:11px; color:var(--gris-claro); display:block; margin-bottom:6px;">Nombre y apellido</label>
        <input type="text" class="sidebar-search" id="nombreInput" placeholder="Nombre que va en la firma..." style="margin-bottom:10px;">

        <label style="font-size:11px; color:var(--gris-claro); display:block; margin-bottom:6px;">Cargo</label>
        <input type="text" class="sidebar-search" id="cargoInput" placeholder="Ingrese cargo..." style="margin-bottom:10px;">

        <label style="font-size:11px; color:var(--gris-claro); display:block; margin-bottom:6px;">Email</label>
        <input type="email" class="sidebar-search" id="emailInput" placeholder="Ingrese email..." style="margin-bottom:10px;">

        <label style="font-size:11px; color:var(--gris-claro); display:block; margin-bottom:6px;">País / Código</label>
        <select class="sucursal-select" id="paisSelect" style="margin-bottom:10px; margin-top:0;">
            <option value="+56">Chile (+56)</option>
            <option value="+51">Perú (+51)</option>
            <option value="+598">Uruguay (+598)</option>
        </select>

        <label style="font-size:11px; color:var(--gris-claro); display:block; margin-bottom:6px;">Celular</label>
        <input type="text" class="sidebar-search" id="telefonoInput" placeholder="+56" value="+56" maxlength="16" style="margin-bottom:10px;">

        <label style="font-size:11px; color:var(--gris-claro); display:block; margin-bottom:6px;">Teléfono / Anexo</label>
        <input type="text" class="sidebar-search" id="telefono2Input" placeholder="+56" value="+56" maxlength="16" style="margin-bottom:0;">
    </div>

    <h3 style="margin-top:24px;">Sucursales</h3>
    <select class="sucursal-select" id="sucursalSelect" style="margin-bottom:10px;">
        <option value="">Seleccionar sucursal...</option>
    </select>

    <label style="font-size:11px; color:var(--gris-claro); display:block; margin-bottom:6px;">Dirección firma</label>
    <textarea class="sidebar-search" id="direccionInput" placeholder="Dirección que irá en la firma..." rows="3" style="height:72px; resize:vertical; line-height:1.25; padding-top:10px;"></textarea>
</div>

<div class="zona-firma">
    <div class="toolbar">
        <a class="btn btn-inicio" href="index.php">← Inicio</a>
        <img class="toolbar-logo" src="https://raw.githubusercontent.com/DesarrolloTreck/test/refs/heads/main/Logo%20Treck_Blanco%20Amarillo_72ppp.png" alt="Logo Treck">
        <button class="btn btn-primary" onclick="exportToImage()">Exportar como Imagen</button>
    </div>

    <div style="font-size:12px; color:#666; margin:20px 0; display:flex; gap:24px; justify-content:center; flex-wrap:wrap; background:rgba(0,0,0,.03); padding:12px 20px; border-radius:10px; border:1px solid rgba(0,0,0,.05);">
        <span>● Clic para seleccionar</span>
        <span>● Doble clic para editar</span>
        <span>● O edite en el sidebar</span>
    </div>

    <div id="workspace-wrapper">
        <div id="workspace-container">
            <img id="targetImage" crossorigin="anonymous" src="https://raw.githubusercontent.com/DesarrolloTreck/test/refs/heads/main/TEMPLATE%20PIE%20DE%20FIRMA_72ppp.jpg" alt="Imagen fija">
            <img id="overlayIcon1" class="overlay-icon" crossorigin="anonymous" src="https://raw.githubusercontent.com/DesarrolloTreck/test/refs/heads/main/iconos-01.png" alt="Icono celular">
            <img id="overlayIcon2" class="overlay-icon" crossorigin="anonymous" src="https://raw.githubusercontent.com/DesarrolloTreck/test/refs/heads/main/iconos-02.png" alt="Icono teléfono">
            <img id="overlayIcon3" class="overlay-icon" crossorigin="anonymous" src="https://raw.githubusercontent.com/DesarrolloTreck/test/refs/heads/main/iconos-03.png" alt="Icono dirección">
        </div>
    </div>

    <div id="toast">Imagen generada</div>
</div>

<script>
const colaboradores = <?php echo json_encode($colaboradores, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;
const sucursales = <?php echo json_encode($sucursales, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;

const container = document.getElementById('workspace-container');
const targetImage = document.getElementById('targetImage');
const searchInput = document.getElementById('searchInput');
const colaboradorList = document.getElementById('colaboradorList');
const sucursalSelect = document.getElementById('sucursalSelect');
const paisSelect = document.getElementById('paisSelect');
const nombreInput = document.getElementById('nombreInput');
const cargoInput = document.getElementById('cargoInput');
const emailInput = document.getElementById('emailInput');
const direccionInput = document.getElementById('direccionInput');
const telefonoInput = document.getElementById('telefonoInput');
const telefono2Input = document.getElementById('telefono2Input');

let selectedEl = null;
let campos = {};
let selectedColaborador = null;

window.addEventListener('DOMContentLoaded', () => {
    renderColaboradores([]);
    renderSucursales(sucursales);

    const initialFields = [
        // El nombre ahora se puede editar con doble clic, igual que los demas:
        // antes era el unico que no se dejaba.
        { x: 28, y: 15, text: "Nombre y apellido", size: 2.5, id: "campo1", editable: true },
        { x: 28, y: 30, text: "Cargo", size: 1.8, id: "campo2", editable: true },
        { x: 28, y: 46, text: "Email", size: 1.7, id: "campo3", editable: true },
        { x: 30.4, y: 61.5, text: "celular", size: 1.5, id: "campo4", editable: true, hidden: true },
        { x: 44.5, y: 61.5, text: "telefono", size: 1.5, id: "campo6", editable: true, hidden: true },
        { x: 30.4, y: 77, text: "Direccion", size: 1.5, id: "campo5", editable: true }
    ];

    initialFields.forEach(field => {
        const box = createFixedField(field.x, field.y, field.text, field.size, field.editable);
        box.id = field.id;
        if (field.hidden) box.style.display = 'none';
        campos[field.id] = box;
    });

    document.getElementById('overlayIcon3').style.display = 'block';
    actualizarTelefonos();
});

function normalizarTexto(txt) {
    return (txt || '').toString().normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
}

function renderColaboradores(lista) {
    if (lista.length === 0) {
        colaboradorList.innerHTML = '<div class="empty-box">Escribe al menos 3 letras para buscar...</div>';
        return;
    }

    colaboradorList.innerHTML = lista.map(c => `
        <div class="colaborador-item" data-id="${c.id}" onclick="seleccionarColaborador(${c.id})">
            <div>${escapeHtml(c.Nombre || '')}</div>
            <div class="cargo">${escapeHtml(c.Cargo || 'Sin cargo')}</div>
        </div>
    `).join('');
}

function renderSucursales(lista) {
    sucursalSelect.innerHTML = '<option value="">Seleccionar sucursal...</option>' +
        lista.map((s, i) => `<option value="${i}">${escapeHtml(s.Sucursal)} - ${escapeHtml(s.Ciudad)}</option>`).join('');
}

function seleccionarColaborador(id) {
    const colaborador = colaboradores.find(c => Number(c.id) === Number(id));
    if (!colaborador) return;

    selectedColaborador = colaborador;

    document.querySelectorAll('.colaborador-item').forEach(el => el.classList.remove('selected'));
    document.querySelector(`.colaborador-item[data-id="${id}"]`)?.classList.add('selected');

    /* El nombre se acorta con la regla de siempre y ese mismo texto queda en el
       input: asi lo que se ve escrito es exactamente lo que sale en la firma, y
       desde ahi se puede cambiar por el de la persona que usa la cuenta. */
    const nombreParaFirma = nombreFirma(colaborador.Nombre || '');
    campos.campo1.innerText = nombreParaFirma || 'Nombre y apellido';
    campos.campo2.innerText = colaborador.Cargo || 'Cargo';
    campos.campo3.innerText = colaborador.Email ? colaborador.Email.toLowerCase() : 'Email';

    nombreInput.value = nombreParaFirma;
    cargoInput.value = colaborador.Cargo || '';
    emailInput.value = colaborador.Email || '';

    const prefix = paisSelect.value;
    telefonoInput.value = colaborador.Celular && colaborador.Celular.toLowerCase() !== 'no' ? colaborador.Celular : prefix;
    telefono2Input.value = colaborador.Anexo && colaborador.Anexo.toLowerCase() !== 'no' ? colaborador.Anexo : prefix;

    seleccionarSucursalPorNombre(colaborador.Sucursal || '');
    actualizarTelefonos();
}

function nombreFirma(nombre) {
    const texto = String(nombre || '').trim().replace(/\s+/g, ' ');
    if (!texto) return '';

    const partes = texto.split(' ');

    // Si el nombre es corto, se muestra completo como venía antes.
    if (partes.length <= 3) {
        return texto;
    }

    const lower = partes.map(p => p.toLowerCase());
    const inicioApellidoCompuesto = ['san', 'santa', 'santo'];
    const particulasApellido = ['de', 'del', 'da', 'dos', 'das', 'van', 'von'];
    const conectoresApellido = ['la', 'las', 'los', 'el'];

    // Regla original: para nombres largos se muestra primer nombre + apellido paterno.
    // Ejemplo: Juan Pablo Perez Soto => Juan Perez.
    // Ajuste: si el apellido paterno es compuesto, se conserva completo.
    // Ejemplo: Pablo San Martin Bustos => Pablo San Martin.
    let idxApellido = 2;

    // Caso: Nombre + apellido compuesto + apellido materno.
    // Ejemplo: Pablo San Martin Bustos.
    if (inicioApellidoCompuesto.includes(lower[1]) || particulasApellido.includes(lower[1])) {
        idxApellido = 1;
    }

    let apellido = partes[idxApellido] || '';
    const token = lower[idxApellido] || '';

    if (inicioApellidoCompuesto.includes(token) && partes[idxApellido + 1]) {
        apellido = partes[idxApellido] + ' ' + partes[idxApellido + 1];
    } else if (particulasApellido.includes(token)) {
        apellido = partes[idxApellido];
        if (partes[idxApellido + 1] && conectoresApellido.includes(lower[idxApellido + 1])) {
            apellido += ' ' + partes[idxApellido + 1];
            if (partes[idxApellido + 2]) apellido += ' ' + partes[idxApellido + 2];
        } else if (partes[idxApellido + 1]) {
            apellido += ' ' + partes[idxApellido + 1];
        }
    }

    return (partes[0] + ' ' + apellido).trim();
}

function aplicarDireccionFirma(direccion, ciudad) {
    const linea1 = String(direccion || '').trim();
    const linea2 = String(ciudad || '').trim();

    if (direccionInput) {
        direccionInput.value = [linea1, linea2].filter(Boolean).join('\n');
    }

    if (campos.campo5) {
        campos.campo5.innerHTML = [linea1, linea2].filter(Boolean).map(escapeHtml).join('<br>') || 'Direccion';
    }
}

function seleccionarSucursalPorNombre(nombreSucursal) {
    const normal = normalizarTexto(nombreSucursal);

    if (!normal) return;

    let idx = sucursales.findIndex(s => normalizarTexto(s.Sucursal) === normal);

    if (idx === -1) {
        idx = sucursales.findIndex(s => {
            const suc = normalizarTexto(s.Sucursal);
            return normal.includes(suc) || suc.includes(normal);
        });
    }

    if (idx >= 0) {
        sucursalSelect.value = idx;
        const suc = sucursales[idx];
        aplicarDireccionFirma(suc['Direccion Instalacion'], suc.Ciudad);
    }
}

sucursalSelect.addEventListener('change', (e) => {
    const idx = e.target.value;
    if (idx === '' || !campos.campo5) return;

    const suc = sucursales[idx];
    aplicarDireccionFirma(suc['Direccion Instalacion'], suc.Ciudad);
});

paisSelect.addEventListener('change', (e) => {
    const prefix = e.target.value;
    telefonoInput.value = prefix;
    telefono2Input.value = prefix;
    telefonoInput.placeholder = prefix;
    telefono2Input.placeholder = prefix;
    actualizarTelefonos();
});

searchInput.addEventListener('input', (e) => {
    const term = normalizarTexto(e.target.value);

    if (term.length < 3) {
        renderColaboradores([]);
        return;
    }

    const searchWords = term.split(/\s+/).filter(w => w.length > 0);

    const filtrados = colaboradores.filter(c => {
        const texto = normalizarTexto(`${c.Nombre || ''} ${c.Cargo || ''} ${c.Sucursal || ''} ${c.Email || ''}`);
        return searchWords.every(word => texto.includes(word));
    }).slice(0, 50);

    renderColaboradores(filtrados);
});

nombreInput.addEventListener('input', (e) => {
    campos.campo1.innerText = e.target.value || 'Nombre y apellido';
});

cargoInput.addEventListener('input', (e) => {
    campos.campo2.innerText = e.target.value || 'Cargo';
});

emailInput.addEventListener('input', (e) => {
    campos.campo3.innerText = (e.target.value || 'Email').toLowerCase();
});

direccionInput.addEventListener('input', (e) => {
    const lineas = String(e.target.value || '')
        .split(/\r?\n/)
        .map(l => l.trim())
        .filter(Boolean);
    campos.campo5.innerHTML = lineas.length ? lineas.map(escapeHtml).join('<br>') : 'Direccion';
});

telefonoInput.addEventListener('input', formatCelular);
telefono2Input.addEventListener('input', formatTelefono);

function formatCelular(e) {
    const prefix = paisSelect.value;
    let value = e.target.value.replace(/[^0-9+]/g, '');

    if (!value.startsWith(prefix)) {
        value = prefix + value.replace(/^\+\d*/, '');
    }

    const digitsOnly = value.slice(prefix.length).replace(/[^0-9]/g, '');
    let formatted = prefix;

    if (prefix === '+598') {
        const d = digitsOnly.slice(0, 8);
        if (d.length > 0) {
            formatted += ' ' + d.slice(0, 2);
            if (d.length > 2) formatted += ' ' + d.slice(2, 5);
            if (d.length > 5) formatted += ' ' + d.slice(5, 8);
        }
    } else if (prefix === '+51') {
        const d = digitsOnly.slice(0, 9);
        if (d.length > 0) {
            formatted += ' ' + d.slice(0, 3);
            if (d.length > 3) formatted += ' ' + d.slice(3, 6);
            if (d.length > 6) formatted += ' ' + d.slice(6, 9);
        }
    } else {
        const d = digitsOnly.slice(0, 9);
        if (d.length > 0) {
            formatted += ' ' + d.slice(0, 1);
            if (d.length > 1) formatted += ' ' + d.slice(1, 5);
            if (d.length > 5) formatted += ' ' + d.slice(5, 9);
        }
    }

    e.target.value = formatted;
    actualizarTelefonos();
}

function formatTelefono(e) {
    const prefix = paisSelect.value;
    let value = e.target.value.replace(/[^0-9+]/g, '');

    if (!value.startsWith(prefix) && !/^\d{2,5}$/.test(value)) {
        value = prefix + value.replace(/^\+\d*/, '');
    }

    const digitsOnly = value.slice(value.startsWith(prefix) ? prefix.length : 0).replace(/[^0-9]/g, '');
    let formatted = value.startsWith(prefix) ? prefix : '';

    if (!value.startsWith(prefix) && /^\d{2,5}$/.test(value)) {
        e.target.value = value;
        actualizarTelefonos();
        return;
    }

    if (prefix === '+598' || prefix === '+51') {
        const d = digitsOnly.slice(0, 8);
        if (d.length > 0) {
            formatted += ' ' + d.slice(0, 2);
            if (d.length > 2) formatted += ' ' + d.slice(2, 5);
            if (d.length > 5) formatted += ' ' + d.slice(5, 8);
        }
    } else {
        const d = digitsOnly.slice(0, 9);
        if (d.length > 0) {
            formatted += ' ' + d.slice(0, 2);
            if (d.length > 2) formatted += ' ' + d.slice(2, 5);
            if (d.length > 5) formatted += ' ' + d.slice(5, 9);
        }
    }

    e.target.value = formatted;
    actualizarTelefonos();
}

function actualizarTelefonos() {
    const prefix = paisSelect.value;
    const celular = telefonoInput.value.trim();
    const telefono = telefono2Input.value.trim();

    const celularValido = celular && celular !== prefix && celular.toLowerCase() !== 'no';
    const telefonoValido = telefono && telefono !== prefix && telefono.toLowerCase() !== 'no';

    const icon1 = document.getElementById('overlayIcon1');
    const icon2 = document.getElementById('overlayIcon2');
    const icon3 = document.getElementById('overlayIcon3');

    if (celularValido && telefonoValido) {
        campos.campo4.style.display = 'block';
        campos.campo4.style.left = '30.4%';
        campos.campo4.innerText = celular;

        campos.campo6.style.display = 'block';
        campos.campo6.style.left = '44.5%';
        campos.campo6.innerText = telefono;

        icon1.style.display = 'block';
        icon1.style.left = '28%';
        icon2.style.display = 'block';
        icon2.style.left = '42%';
        icon3.style.display = 'block';
    } else if (celularValido && !telefonoValido) {
        campos.campo4.style.display = 'block';
        campos.campo4.style.left = '30.4%';
        campos.campo4.innerText = celular;

        campos.campo6.style.display = 'none';
        icon1.style.display = 'block';
        icon1.style.left = '28%';
        icon2.style.display = 'none';
        icon3.style.display = 'block';
    } else if (!celularValido && telefonoValido) {
        campos.campo4.style.display = 'none';

        campos.campo6.style.display = 'block';
        campos.campo6.style.left = '30.4%';
        campos.campo6.innerText = telefono;

        icon1.style.display = 'none';
        icon2.style.display = 'block';
        icon2.style.left = '28%';
        icon3.style.display = 'block';
    } else {
        campos.campo4.style.display = 'none';
        campos.campo6.style.display = 'none';
        icon1.style.display = 'none';
        icon2.style.display = 'none';
        icon3.style.display = 'block';
    }
}

container.addEventListener('mousedown', (e) => {
    if (e.target === targetImage || e.target === container) clearSelection();
});

function createFixedField(xPct, yPct, defaultText, defaultSize, editable) {
    const box = document.createElement('div');
    box.className = 'text-box';
    box.innerText = defaultText;
    box.dataset.size = defaultSize;
    box.dataset.editable = editable;

    Object.assign(box.style, {
        left: xPct + '%',
        top: yPct + '%',
        fontSize: defaultSize + 'cqw'
    });

    container.appendChild(box);
    setupEvents(box);
    return box;
}

function setupEvents(box) {
    box.addEventListener('mousedown', (e) => {
        if (box.isContentEditable) return;
        e.preventDefault();
        selectElement(box);
    });

    if (box.dataset.editable === 'true') {
        box.addEventListener('dblclick', () => {
            box.contentEditable = true;
            box.classList.add('is-editing');
            box.focus();
            document.execCommand('selectAll', false, null);
        });

        box.addEventListener('input', () => {
            if (box.id === 'campo1') {
                nombreInput.value = box.innerText;
            } else if (box.id === 'campo2') {
                cargoInput.value = box.innerText;
            } else if (box.id === 'campo3') {
                emailInput.value = box.innerText.toLowerCase();
                box.innerText = box.innerText.toLowerCase();
            } else if (box.id === 'campo5') {
                direccionInput.value = box.innerText;
            } else if (box.id === 'campo4') {
                telefonoInput.value = box.innerText;
                actualizarTelefonos();
            } else if (box.id === 'campo6') {
                telefono2Input.value = box.innerText;
                actualizarTelefonos();
            }
        });
    }

    box.addEventListener('blur', () => {
        box.contentEditable = false;
        box.classList.remove('is-editing');
        if (!box.innerText.trim()) box.innerText = "Texto Vacio";
    });
}

function selectElement(box) {
    if (selectedEl) selectedEl.classList.remove('selected');
    selectedEl = box;
    selectedEl.classList.add('selected');
}

function clearSelection() {
    if (selectedEl) selectedEl.classList.remove('selected');
    selectedEl = null;
}

function exportToImage() {
    const nombre = campos.campo1?.innerText.trim() || '';
    const email = campos.campo3?.innerText.trim() || '';
    const direccion = campos.campo5?.innerText.trim() || '';

    if (!nombre || nombre === 'Nombre y apellido' || nombre === 'Texto Vacio') {
        showToast("Falta completar: Nombre y apellido");
        return;
    }
    if (!email || email === 'Email' || email === 'Texto Vacio') {
        showToast("Falta completar: Email");
        return;
    }
    if (!direccion || direccion === 'Direccion' || direccion === 'Texto Vacio') {
        showToast("Falta completar: Dirección");
        return;
    }

    clearSelection();
    showToast("Procesando imagen...");

    const canvas = document.createElement('canvas');
    const ctx = canvas.getContext('2d');

    const nativeW = targetImage.naturalWidth;
    const nativeH = targetImage.naturalHeight;

    if (nativeW === 0 || nativeH === 0) {
        showToast("Error: imagen aún no cargada");
        return;
    }

    canvas.width = nativeW;
    canvas.height = nativeH;

    ctx.drawImage(targetImage, 0, 0, nativeW, nativeH);

    const containerRect = container.getBoundingClientRect();

    ['overlayIcon1', 'overlayIcon2', 'overlayIcon3'].forEach(id => {
        const icon = document.getElementById(id);
        if (!icon || !icon.complete || icon.naturalWidth === 0 || icon.style.display === 'none') return;

        const iconRect = icon.getBoundingClientRect();
        const x = (iconRect.left - containerRect.left) / containerRect.width * nativeW;
        const y = (iconRect.top - containerRect.top) / containerRect.height * nativeH;
        const w = iconRect.width / containerRect.width * nativeW;
        const h = iconRect.height / containerRect.height * nativeH;

        ctx.drawImage(icon, x, y, w, h);
    });

    document.querySelectorAll('.text-box').forEach(box => {
        if (box.style.display === 'none') return;

        const xPct = parseFloat(box.style.left);
        const yPct = parseFloat(box.style.top);
        const sizeCqw = parseFloat(box.dataset.size);

        const posX = (xPct / 100) * nativeW;
        const posY = (yPct / 100) * nativeH;
        const fontSizePx = (sizeCqw / 100) * nativeW;
        const fontWeight = box.id === 'campo1' ? '600' : 'normal';

        ctx.font = `${fontWeight} ${fontSizePx}px "Akhand", system-ui, sans-serif`;
        ctx.textAlign = "left";
        ctx.textBaseline = "middle";
        ctx.lineWidth = fontSizePx * 0.1;
        ctx.strokeStyle = "#000000";
        ctx.lineJoin = "round";

        const lines = box.innerHTML.split('<br>');
        const lineHeight = fontSizePx * 1.3;

        lines.forEach((line, i) => {
            const text = line.replace(/<[^>]+>/g, '').trim();
            const lineY = posY + (i * lineHeight);

            ctx.strokeText(text, posX, lineY);
            ctx.fillStyle = "#ffffff";
            ctx.fillText(text, posX, lineY);
        });
    });

    try {
        const dataURL = canvas.toDataURL('image/jpeg', 0.95);
        const link = document.createElement('a');
        const nombreArchivo = (campos.campo1?.innerText || 'firma_treck').toLowerCase().replace(/\s+/g, '_').replace(/[^a-z0-9_ñáéíóúü-]/gi, '');
        link.download = `${nombreArchivo}_firma_treck.jpg`;
        link.href = dataURL;
        link.click();
        showToast("Exportación completada");
    } catch (err) {
        console.error(err);
        showToast("Error de CORS al exportar imagen");
    }
}

function showToast(msg) {
    const t = document.getElementById('toast');
    t.innerText = msg;
    t.classList.add('show');
    setTimeout(() => t.classList.remove('show'), 3500);
}

function escapeHtml(text) {
    return String(text ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}
</script>
</body>
</html>
