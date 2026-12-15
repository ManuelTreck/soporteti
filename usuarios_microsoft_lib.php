<?php
/*
   ACTUALIZAR EL MAESTRO DE USUARIOS DESDE MICROSOFT 365

   El tenant de Microsoft (Centro de administración > Usuarios activos >
   Exportar usuarios) es el que está al día: quién trabaja, su cargo, su área y
   su oficina. Esto lee ese archivo —CSV o Excel— y propone dejar Usuarios igual,
   en dos pasos: primero se muestra qué cambiaría y recién después se aplica.

   A cada ficha se la reconoce por su correo (el principal o cualquiera de los
   alias de la cuenta). Lo que se propone:
     datos     cargo, área y sucursal, cuando la cuenta es de una persona y hay
               una sola ficha activa con ese correo. Las fichas que comparten una
               casilla (13 "Despacho Santiago" con despachostgo@) no se tocan.
     bloquear  fichas activas con correo @treck.cl que ya no están en Microsoft,
               o cuya cuenta está bloqueada allá: la persona ya no trabaja acá.
     crear     cuentas con licencia que no tienen ficha: se crea la ficha con un
               RUT provisorio (99xxxxxxx-0, el mismo del botón "Sin RUT"), porque
               el archivo no trae el RUT. Las casillas (B2B, DPD) salen desmarcadas.
     correo    si ya hay una ficha activa con ese mismo nombre y un correo que ya no
               existe, no se crea otra: a esa se le pone el correo nuevo.
   Y lo que solo se muestra, para resolverlo a mano: fichas bloqueadas cuya
   cuenta sigue con licencia (se está pagando).

   Los correos de Perú (.pe) y Uruguay (.uy) son de otros tenants: no se tocan.
   Nunca se guarda la ficha entera: solo los campos que cambian.
*/

/* Para comparar textos sin pelear con tildes, mayúsculas, puntos ni guiones. */
function claveMs(string $s): string {
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    $k = preg_replace('/[^a-z0-9]/', '', $s);
    /* Lo mismo con otro nombre: no es un cambio. */
    $iguales = ['rrhh' => 'recursoshumanos', 'planeacion' => 'planificacion'];
    return $iguales[$k] ?? $k;
}

/* Igual, pero con espacios entre palabras: para buscar una sucursal dentro de otra. */
function palabrasMs(string $s): string {
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $s));
}

/* Las filas de un .xlsx como [título => valor], sin librerías. */
function filasXlsxMs(string $ruta): array {
    $zip = new ZipArchive();
    if ($zip->open($ruta) !== true) throw new RuntimeException('No se pudo abrir el Excel.');
    $shared = [];
    if (($x = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
        $sx = @simplexml_load_string($x);
        if ($sx) foreach ($sx->si as $si) {
            $t = isset($si->t) ? (string)$si->t : '';
            foreach ($si->r as $r) $t .= (string)$r->t;
            $shared[] = $t;
        }
    }
    $hoja = $zip->getFromName('xl/worksheets/sheet1.xml');
    if ($hoja === false) throw new RuntimeException('El Excel no trae hojas.');
    $sh = @simplexml_load_string($hoja);
    $filas = [];
    $cab = null;
    foreach ($sh->sheetData->row as $row) {
        $vals = [];
        foreach ($row->c as $c) {
            $v = (string)$c->v;
            if ((string)$c['t'] === 's') $v = $shared[(int)$v] ?? '';
            elseif ((string)$c['t'] === 'inlineStr') $v = (string)$c->is->t;
            $vals[preg_replace('/\d+/', '', (string)$c['r'])] = trim($v);
        }
        if ($cab === null) { $cab = $vals; continue; }
        $f = [];
        foreach ($cab as $col => $titulo) $f[$titulo] = $vals[$col] ?? '';
        $filas[] = $f;
    }
    return $filas;
}

function filasCsvMs(string $ruta): array {
    $h = fopen($ruta, 'r');
    if (!$h) throw new RuntimeException('No se pudo abrir el CSV.');
    $primera = (string)fgets($h);
    $sep = substr_count($primera, ';') > substr_count($primera, ',') ? ';' : ',';
    rewind($h);
    $cab = fgetcsv($h, 0, $sep);
    if (!$cab) throw new RuntimeException('El CSV viene vacío.');
    $cab = array_map(fn($c) => trim((string)$c, "\xEF\xBB\xBF \t"), $cab);
    $filas = [];
    while (($r = fgetcsv($h, 0, $sep)) !== false) {
        if (count(array_filter($r, fn($x) => trim((string)$x) !== '')) === 0) continue;
        $f = [];
        foreach ($cab as $i => $titulo) $f[$titulo] = trim((string)($r[$i] ?? ''));
        $filas[] = $f;
    }
    fclose($h);
    return $filas;
}

/*
   Lee el archivo de Microsoft. Acepta el CSV tal como se exporta (en inglés) y el
   Excel con las columnas renombradas (Cargo, Area). Devuelve una cuenta por fila.
*/
function leerTenantMs(string $ruta, string $ext): array {
    $filas = $ext === 'xlsx' ? filasXlsxMs($ruta) : filasCsvMs($ruta);
    $dato = function (array $f, array $nombres): ?string {
        foreach ($f as $titulo => $v) if (in_array(claveMs($titulo), $nombres, true)) return trim((string)$v);
        return null;
    };
    $cuentas = [];
    foreach ($filas as $f) {
        $upn = mb_strtolower((string)$dato($f, ['userprincipalname', 'nombreprincipaldeusuario', 'upn']), 'UTF-8');
        if ($upn === '' || strpos($upn, '@') === false) continue;
        $correos = [$upn];
        foreach (explode('+', (string)$dato($f, ['proxyaddresses', 'direccionesproxy'])) as $p) {
            if (preg_match('/^smtp:(.+)$/i', trim($p), $m)) $correos[] = mb_strtolower(trim($m[1]), 'UTF-8');
        }
        $lic = $dato($f, ['licenses', 'licencias']);
        $bloq = $dato($f, ['blockcredential', 'bloquearcredenciales', 'iniciodesesionbloqueado']);
        $nombre = trim(preg_replace('/\s*-\s*Treck S\.?A\.?\s*$/iu', '', (string)$dato($f, ['displayname', 'nombreparamostrar', 'nombre'])));
        $cuentas[] = [
            'upn'       => $upn,
            'correos'   => array_values(array_unique(array_filter($correos))),
            'nombre'    => $nombre,
            'persona'   => trim((string)$dato($f, ['firstname', 'nombredepila'])) !== '' || trim((string)$dato($f, ['lastname', 'apellidos'])) !== '',
            'cargo'     => (string)$dato($f, ['title', 'cargo', 'puesto']),
            'area'      => (string)$dato($f, ['department', 'area', 'departamento']),
            'oficina'   => (string)$dato($f, ['office', 'oficina']),
            /* null = el archivo no lo dice (el Excel recortado no trae estas columnas) */
            'licencia'  => $lic === null ? null : ($lic !== '' && strcasecmp($lic, 'Unlicensed') !== 0),
            'licencias' => (string)$lic,
            'bloqueada' => $bloq === null ? null : strcasecmp($bloq, 'True') === 0,
        ];
    }
    if (!$cuentas) throw new RuntimeException('No encontré cuentas: hace falta la columna "User principal name".');
    return $cuentas;
}

/* El correo es de Chile (este tenant). Perú y Uruguay están en otros. */
function correoDelTenantMs(string $correo): bool {
    return (bool)preg_match('/@treck\.cl$/i', trim($correo));
}

/*
   El valor que ya usa Usuarios para lo mismo: "Logistica" del tenant es
   "Logística" en Usuarios, y "C.D. Valle Grande" es "Valle Grande". Si no hay
   ninguno parecido, null.
*/
function valorConocidoMs(string $valor, array $conocidos, bool $contenido = false): ?string {
    $k = claveMs($valor);
    if ($k === '') return null;
    if (isset($conocidos[$k])) return $conocidos[$k];
    if (!$contenido) return null;
    $p = ' ' . palabrasMs($valor) . ' ';
    $mejor = null;
    foreach ($conocidos as $v) {
        $pv = palabrasMs($v);
        if ($pv !== '' && strpos($p, ' ' . $pv . ' ') !== false && strlen($pv) > strlen(palabrasMs((string)$mejor))) $mejor = $v;
    }
    return $mejor;
}

/* De cada valor, la forma más usada en Usuarios ("Logística" antes que "Logistica"). */
function conocidosMs(PDO $pdo, string $columna): array {
    $cuenta = [];
    foreach ($pdo->query("SELECT TRIM($columna) v, COUNT(*) n FROM usuarios WHERE TRIM(COALESCE($columna, '')) <> '' GROUP BY TRIM($columna)") as $r) {
        $k = claveMs($r['v']);
        if (!isset($cuenta[$k]) || $r['n'] > $cuenta[$k][1]) $cuenta[$k] = [$r['v'], (int)$r['n']];
    }
    return array_map(fn($x) => $x[0], $cuenta);
}

function planMicrosoftMs(PDO $pdo, array $cuentas): array {
    $esActivo = fn($b) => in_array(mb_strtolower(trim((string)$b), 'UTF-8'), ['', 'no', '0', 'activo'], true);
    $fichas = $pdo->query("SELECT rut, TRIM(COALESCE(nombre, '')) nombre, LOWER(TRIM(COALESCE(correo, ''))) correo,
                                  TRIM(COALESCE(cargo, '')) cargo, TRIM(COALESCE(area, '')) area, TRIM(COALESCE(sucursal, '')) sucursal,
                                  bloqueado, TRIM(COALESCE(anexo, '')) anexo, TRIM(COALESCE(nombre_equipo, '')) equipo
                             FROM usuarios WHERE TRIM(COALESCE(nombre, '')) <> ''")->fetchAll(PDO::FETCH_ASSOC);
    $areas = conocidosMs($pdo, 'area');
    $sucursales = conocidosMs($pdo, 'sucursal');

    $porCorreo = [];   // correo => índice de la cuenta
    foreach ($cuentas as $i => $c) foreach ($c['correos'] as $co) $porCorreo[$co] = $i;

    $fichasDe = [];    // índice de la cuenta => [fichas]
    foreach ($fichas as $f) {
        $i = $porCorreo[$f['correo']] ?? null;
        if ($i !== null) $fichasDe[$i][] = $f;
    }

    /* Las fichas activas cuyo correo ya no existe, por nombre: si aparece una cuenta
       nueva con ese mismo nombre, es la misma persona con correo nuevo. */
    $huerfanasPorNombre = [];
    foreach ($fichas as $f) {
        if (!$esActivo($f['bloqueado']) || !correoDelTenantMs($f['correo'])) continue;
        if (isset($porCorreo[$f['correo']])) continue;
        $huerfanasPorNombre[palabrasMs($f['nombre'])][] = $f;
    }
    $cambianCorreo = [];   // rut => correo nuevo
    /* Todas las fichas por nombre (activas y bloqueadas): si ya hay alguien con ese
       nombre, no se crea otra ficha; se avisa para revisarlo a mano. */
    $todasPorNombre = [];
    foreach ($fichas as $f) $todasPorNombre[palabrasMs($f['nombre'])][] = $f;

    $acciones = [];
    $avisos = ['nuevos' => [], 'casillas_nuevas' => [], 'licencia_bloqueados' => [], 'compartidas' => [], 'sin_sucursal' => [], 'mismo_nombre' => []];
    $traeLicencias = isset($cuentas[0]) && $cuentas[0]['licencia'] !== null;
    $yaEstan = 0;
    $otrosPaises = 0;

    foreach ($fichas as $f) {
        if (!$esActivo($f['bloqueado'])) continue;
        if ($f['correo'] === '' || strpos($f['correo'], '@') === false) continue;
        if (!correoDelTenantMs($f['correo'])) { $otrosPaises++; continue; }
        $i = $porCorreo[$f['correo']] ?? null;
        $c = $i !== null ? $cuentas[$i] : null;
        if ($c === null || $c['bloqueada'] === true) {
            $acciones[] = [
                'clave'  => 'bloq:' . $f['rut'],
                'tipo'   => 'bloquear',
                'rut'    => (string)$f['rut'],
                'nombre' => $f['nombre'],
                'correo' => $f['correo'],
                'motivo' => $c === null ? 'Ya no está en Microsoft' : 'Su cuenta está bloqueada en Microsoft',
                /* Una ficha de puesto (Despacho Santiago 1, Equipo Contabilidad) con un
                   correo que ya no existe no se va: el PC sigue ahí. Sale desmarcada. */
                'puesto' => esPuestoMs($f['nombre']),
                'tiene'  => trim(($f['anexo'] !== '' ? 'anexo ' . $f['anexo'] : '') . ($f['anexo'] !== '' && $f['equipo'] !== '' ? ' · ' : '') . ($f['equipo'] !== '' ? 'PC ' . $f['equipo'] : '')),
            ];
        }
    }

    foreach ($cuentas as $i => $c) {
        $lista = $fichasDe[$i] ?? [];
        $activas = array_values(array_filter($lista, fn($f) => $esActivo($f['bloqueado'])));

        if (!$lista) {
            /* Con licencia. Si el archivo no dice licencias (el Excel recortado), vale
               cualquier cuenta con nombre y apellido: las salas y casillas no tienen. */
            $vigente = $c['licencia'] === null ? $c['persona'] : $c['licencia'];
            if (!$vigente || $c['bloqueada'] === true || !correoDelTenantMs($c['upn'])) continue;
            /* ¿Ya tiene ficha con el correo viejo? Entonces solo cambia el correo. */
            $mismas = $huerfanasPorNombre[palabrasMs($c['nombre'])] ?? [];
            if (count($mismas) === 1) {
                $f = $mismas[0];
                $cambianCorreo[(string)$f['rut']] = $c['upn'];
                $acciones[] = [
                    'clave'  => 'correo:' . $f['rut'] . ':' . substr(sha1($c['upn']), 0, 10),
                    'tipo'   => 'correo',
                    'rut'    => (string)$f['rut'],
                    'nombre' => $f['nombre'],
                    'correo' => $c['upn'],
                    'antes'  => $f['correo'],
                ];
                continue;
            }
            /* Una cuenta dada de baja que quedó con otro nombre ("marcela.jara.inactiva"). */
            if (preg_match('/inactiv|deshabilit|baja/i', $c['upn'])) continue;
            /* Ya hay una ficha con ese nombre (activa o bloqueada): no se duplica. */
            $conNombre = $todasPorNombre[palabrasMs($c['nombre'])] ?? [];
            if ($conNombre) {
                $avisos['mismo_nombre'][] = [
                    'nombre' => $c['nombre'], 'correo' => $c['upn'],
                    'fichas' => array_map(fn($f) => $f['correo'] . ($esActivo($f['bloqueado']) ? '' : ' (bloqueada)'), $conNombre),
                ];
                continue;
            }
            /* Ficha nueva: con lo que trae Microsoft, llevado a los valores que ya usa Usuarios. */
            $area = $c['area'] !== '' ? (valorConocidoMs($c['area'], $areas) ?? mb_substr($c['area'], 0, 100, 'UTF-8')) : '';
            $suc = $c['oficina'] !== '' ? (valorConocidoMs($c['oficina'], $sucursales, true) ?? '') : '';
            $acciones[] = [
                'clave'    => 'crear:' . substr(sha1($c['upn']), 0, 16),
                'tipo'     => 'crear',
                'rut'      => '',
                'nombre'   => $c['nombre'],
                'correo'   => $c['upn'],
                'cargo'    => mb_substr($c['cargo'], 0, 100, 'UTF-8'),
                'area'     => $area,
                'sucursal' => $suc,
                'oficina'  => $c['oficina'],
                /* Una casilla (B2B, DPD, respaldo, Gestion E-Commerce) no es una persona: sale desmarcada. */
                'persona'  => $c['persona'] && !esPuestoMs($c['nombre']) && count(explode(' ', palabrasMs($c['nombre']))) > 1,
                /* Sin la columna de licencias no se sabe si la cuenta se usa: sale desmarcada. */
                'marcar'   => $traeLicencias && $c['persona'] && !esPuestoMs($c['nombre']) && count(explode(' ', palabrasMs($c['nombre']))) > 1,
            ];
            continue;
        }
        if (!$activas) {
            if ($c['licencia'] && !$c['bloqueada']) {
                $avisos['licencia_bloqueados'][] = ['nombre' => $lista[0]['nombre'], 'correo' => $c['upn'], 'licencias' => $c['licencias']];
            }
            continue;
        }
        if ($c['bloqueada']) continue;          // va en "bloquear"
        if (!$c['persona']) continue;           // una casilla (bodega, despacho): no tiene cargo
        if (count($activas) > 1) {
            $avisos['compartidas'][] = ['correo' => $c['upn'], 'fichas' => array_map(fn($f) => $f['nombre'], $activas)];
            continue;
        }

        $f = $activas[0];
        $cambios = [];
        if ($c['cargo'] !== '' && claveMs($c['cargo']) !== claveMs($f['cargo'])) {
            $cambios['cargo'] = [$f['cargo'], mb_substr($c['cargo'], 0, 100, 'UTF-8')];
        }
        if ($c['area'] !== '') {
            $area = valorConocidoMs($c['area'], $areas) ?? mb_substr($c['area'], 0, 100, 'UTF-8');
            if (claveMs($area) !== claveMs($f['area'])) $cambios['area'] = [$f['area'], $area];
        }
        if ($c['oficina'] !== '') {
            $suc = valorConocidoMs($c['oficina'], $sucursales, true);
            if ($suc === null) {
                $avisos['sin_sucursal'][] = ['nombre' => $f['nombre'], 'oficina' => $c['oficina']];
            } elseif (claveMs($suc) !== claveMs($f['sucursal'])
                      /* En Microsoft la Sala de Ventas figura como Casa Matriz; acá es una
                         sucursal propia (y cuenta aparte en licencias): no se mueve. */
                      && !(claveMs($f['sucursal']) === 'saladeventas' && claveMs($suc) === 'casamatriz')) {
                $cambios['sucursal'] = [$f['sucursal'], $suc];
            }
        }
        if (!$cambios) { $yaEstan++; continue; }
        $acciones[] = [
            'clave'   => 'datos:' . $f['rut'] . ':' . substr(sha1(json_encode($cambios, JSON_UNESCAPED_UNICODE)), 0, 10),
            'tipo'    => 'datos',
            'rut'     => (string)$f['rut'],
            'nombre'  => $f['nombre'],
            'correo'  => $c['upn'],
            'cambios' => $cambios,
        ];
    }

    /* A quien se le cambia el correo no se lo bloquea: sigue trabajando acá. */
    $acciones = array_values(array_filter($acciones, fn($a) => !($a['tipo'] === 'bloquear' && isset($cambianCorreo[$a['rut']]))));
    usort($acciones, fn($a, $b) => strcmp($a['tipo'], $b['tipo']) ?: strcasecmp($a['nombre'], $b['nombre']));
    return [
        'acciones'     => $acciones,
        'avisos'       => $avisos,
        'ya_estan'     => $yaEstan,
        'otros_paises' => $otrosPaises,
        'cuentas'      => count($cuentas),
        'con_licencia' => count(array_filter($cuentas, fn($c) => $c['licencia'])),
        'trae_licencias' => isset($cuentas[0]) && $cuentas[0]['licencia'] !== null,
    ];
}

/*
   Aplica lo marcado. El plan se vuelve a armar con los datos de ahora y se hace
   solo lo que siga ahí. Solo se escriben los campos que cambian, y antes se
   guarda en la base cómo estaban esas fichas.
*/
function aplicarMicrosoftMs(PDO $pdo, array $cuentas, array $claves): array {
    $plan = planMicrosoftMs($pdo, $cuentas);
    $marcadas = array_flip(array_map('strval', $claves));
    $hacer = array_values(array_filter($plan['acciones'], fn($a) => isset($marcadas[$a['clave']])));
    $hecho = ['datos' => 0, 'bloquear' => 0, 'crear' => 0, 'correo' => 0, 'ya_no' => count($marcadas) - count($hacer)];
    if (!$hacer) return $hecho;

    $ruts = array_values(array_unique(array_filter(array_column($hacer, 'rut'))));
    if (!$ruts) $ruts = ['0'];
    $st = $pdo->prepare("SELECT rut, nombre, cargo, area, sucursal, bloqueado, f_desvinculado FROM usuarios
                          WHERE rut IN (" . implode(',', array_fill(0, count($ruts), '?')) . ")");
    $st->execute($ruts);
    $pdo->exec("CREATE TABLE IF NOT EXISTS usuarios_microsoft_respaldo (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    fecha DATETIME NOT NULL,
                    datos LONGTEXT NOT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->prepare("INSERT INTO usuarios_microsoft_respaldo (fecha, datos) VALUES (NOW(), ?)")
        ->execute([json_encode($st->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE)]);

    $permitidos = ['cargo', 'area', 'sucursal'];
    $pdo->beginTransaction();
    try {
        $bloquear = $pdo->prepare("UPDATE usuarios SET bloqueado = 'Si',
                                          f_desvinculado = COALESCE(NULLIF(f_desvinculado, '0000-00-00'), CURDATE())
                                    WHERE rut = ?");
        foreach ($hacer as $a) {
            if ($a['tipo'] === 'bloquear') {
                $bloquear->execute([$a['rut']]);
                $hecho['bloquear']++;
                continue;
            }
            if ($a['tipo'] === 'correo') {
                $pdo->prepare("UPDATE usuarios SET correo = ? WHERE rut = ?")->execute([$a['correo'], $a['rut']]);
                $hecho['correo']++;
                continue;
            }
            if ($a['tipo'] === 'crear') {
                $pdo->prepare("INSERT INTO usuarios (rut, dv, nombre, correo, cargo, area, sucursal, bloqueado, fecha_ingreso)
                               VALUES (?, '0', ?, ?, ?, ?, ?, 'No', CURDATE())")
                    ->execute([rutProvisorioMs($pdo), mb_substr($a['nombre'], 0, 150, 'UTF-8'), $a['correo'],
                               $a['cargo'] !== '' ? $a['cargo'] : null, $a['area'] !== '' ? $a['area'] : null,
                               $a['sucursal'] !== '' ? $a['sucursal'] : null]);
                $hecho['crear']++;
                continue;
            }
            $sets = [];
            $vals = [];
            foreach ($a['cambios'] as $campo => [, $nuevo]) {
                if (!in_array($campo, $permitidos, true)) continue;
                $sets[] = "$campo = ?";
                $vals[] = $nuevo;
            }
            if (!$sets) continue;
            $vals[] = $a['rut'];
            $pdo->prepare("UPDATE usuarios SET " . implode(', ', $sets) . " WHERE rut = ?")->execute($vals);
            $hecho['datos']++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return $hecho;
}

/* Si el nombre de la ficha es de un puesto y no de una persona. */
function esPuestoMs(string $nombre): bool {
    $k = ' ' . palabrasMs($nombre) . ' ';
    foreach (['despacho', 'bodega', 'equipo', 'cajero', 'huellero', 'estampados', 'treck', 'desarrollo', 'b2b',
              'recepcion', 'asistente', 'operaciones', 'inventario', 'logistica', 'ventas', 'sala', 'caja', 'informaciones',
              'dpd', 'respaldo', 'marketing', 'gestion', 'digital', 'ecommerce', 'commerce'] as $w) {
        if (strpos($k, ' ' . $w . ' ') !== false) return true;
    }
    return false;
}

/*
   CONTRASEÑAS DE CORREO

   Las claves de las casillas se cambian en Microsoft y se anotan en un Excel
   (Nombre, Área, Sucursal, Correo, PW). Esto deja la clave de cada ficha igual a
   la del Excel, por el correo. Si varias fichas comparten una casilla (las de
   Despacho), todas reciben la misma clave: es la misma casilla. Las fichas
   bloqueadas no se tocan. Las claves nunca se muestran en la revisión.
*/
function leerClavesMs(string $ruta, string $ext): array {
    $filas = $ext === 'xlsx' ? filasXlsxMs($ruta) : filasCsvMs($ruta);
    $claves = [];
    foreach ($filas as $f) {
        $correo = '';
        $pw = null;
        foreach ($f as $titulo => $v) {
            $k = claveMs((string)$titulo);
            if (in_array($k, ['correo', 'email', 'mail', 'userprincipalname', 'correoelectronico'], true)) $correo = mb_strtolower(trim((string)$v), 'UTF-8');
            if (in_array($k, ['pw', 'pass', 'password', 'clave', 'contrasena', 'passcorreo', 'clavecorreo'], true)) $pw = (string)$v;
        }
        if ($correo === '' || strpos($correo, '@') === false || $pw === null || trim($pw) === '') continue;
        $claves[$correo] = $pw;   /* si un correo viene dos veces, vale la última fila */
    }
    if (!$claves) throw new RuntimeException('No encontré claves: hacen falta las columnas "Correo" y "PW" (o "Contraseña").');
    return $claves;
}

function planClavesMs(PDO $pdo, array $claves): array {
    $esActivo = fn($b) => in_array(mb_strtolower(trim((string)$b), 'UTF-8'), ['', 'no', '0', 'activo'], true);
    $acciones = [];
    $iguales = 0;
    $bloqueadas = 0;
    $hallados = [];
    foreach ($pdo->query("SELECT rut, TRIM(COALESCE(nombre, '')) nombre, LOWER(TRIM(COALESCE(correo, ''))) correo,
                                 COALESCE(pass_correo, '') pass, bloqueado
                            FROM usuarios WHERE TRIM(COALESCE(correo, '')) <> ''") as $u) {
        if (!isset($claves[$u['correo']])) continue;
        $hallados[$u['correo']] = true;
        if (!$esActivo($u['bloqueado'])) { $bloqueadas++; continue; }
        if ($u['pass'] === $claves[$u['correo']]) { $iguales++; continue; }
        $acciones[] = [
            /* La clave de la acción no lleva la contraseña: solo un resumen de ella,
               para saber si cambió entre la revisión y el clic. */
            'clave'  => 'pw:' . $u['rut'] . ':' . substr(sha1($claves[$u['correo']]), 0, 10),
            'rut'    => (string)$u['rut'],
            'nombre' => $u['nombre'],
            'correo' => $u['correo'],
            'tenia'  => trim($u['pass']) !== '',
        ];
    }
    usort($acciones, fn($a, $b) => strcasecmp($a['nombre'], $b['nombre']));
    return [
        'acciones'   => $acciones,
        'iguales'    => $iguales,
        'bloqueadas' => $bloqueadas,
        'sin_ficha'  => array_values(array_diff(array_keys($claves), array_keys($hallados))),
        'en_archivo' => count($claves),
    ];
}

function aplicarClavesMs(PDO $pdo, array $claves, array $marcadas): array {
    $plan = planClavesMs($pdo, $claves);
    $marcadas = array_flip(array_map('strval', $marcadas));
    $hacer = array_values(array_filter($plan['acciones'], fn($a) => isset($marcadas[$a['clave']])));
    $hecho = ['claves' => 0, 'ya_no' => count($marcadas) - count($hacer)];
    if (!$hacer) return $hecho;

    $ruts = array_column($hacer, 'rut');
    $st = $pdo->prepare("SELECT rut, nombre, pass_correo FROM usuarios WHERE rut IN (" . implode(',', array_fill(0, count($ruts), '?')) . ")");
    $st->execute($ruts);
    $pdo->exec("CREATE TABLE IF NOT EXISTS usuarios_microsoft_respaldo (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    fecha DATETIME NOT NULL,
                    datos LONGTEXT NOT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->prepare("INSERT INTO usuarios_microsoft_respaldo (fecha, datos) VALUES (NOW(), ?)")
        ->execute([json_encode(['claves_correo' => $st->fetchAll(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE)]);

    $pdo->beginTransaction();
    try {
        $up = $pdo->prepare("UPDATE usuarios SET pass_correo = ? WHERE rut = ?");
        foreach ($hacer as $a) {
            $up->execute([$claves[$a['correo']], $a['rut']]);
            $hecho['claves']++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return $hecho;
}

/* Un RUT provisorio libre, igual que el botón "Sin RUT" de la ficha (99xxxxxxx-0):
   alto, para no chocar con un RUT real. Se cambia por el real cuando se sepa. */
function rutProvisorioMs(PDO $pdo): string {
    $st = $pdo->prepare("SELECT COUNT(*) FROM usuarios WHERE rut = ?");
    for ($i = 0; $i < 300; $i++) {
        $rut = (string)(990000000 + random_int(1000, 999999));
        $st->execute([$rut]);
        if ((int)$st->fetchColumn() === 0) return $rut;
    }
    return (string)(990000000 + time() % 9000000);
}