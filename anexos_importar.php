<?php
/*
   ACTUALIZAR EL CATÁLOGO DE ANEXOS DESDE LA PLANILLA

   La planilla "Anexos Contact Center" (Informática, en SharePoint) es la más
   precisa: por cada anexo trae su número completo, quién lo usa, la sucursal y
   el correo de cada persona. Esto la lee —en Excel o CSV— y deja el catálogo
   igual a ella, en dos pasos: primero se muestra qué cambiaría y recién después
   se aplica.

   Lo que se toma de la planilla:
     anexo     el número corto (505).
     numero    el número completo para llamar desde afuera (224853505).
     nombre    quién lo usa. Puede venir:
                 vacío      -> libre;
                 "Ocupado"  -> ocupado, sin decir de quién;
                 una persona o un puesto ("Recepcion Calama");
                 varias personas separadas por "/" (o " - ") -> compartido.
     sucursal  si viene en blanco, se deja la que ya tenía el catálogo.
     correos   los de cada persona: con ellos se sabe quién es en el maestro de
               usuarios aunque el nombre venga escrito distinto.

   Compartido: lo usan varias personas, o es de un puesto (una recepción, una
   bodega, "Asistentes Antofagasta") que usa cualquiera de ahí. Un compartido se
   le puede dar a varias personas sin quitárselo a nadie.

   La MAC y la observación del catálogo no se tocan: la planilla no las trae.
*/

/* Normaliza un rótulo de columna: "Número", "NUMERO " -> "numero". */
function rotuloImportAnexos(string $t): string {
    $t = mb_strtolower(trim($t), 'UTF-8');
    $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n', '°' => '', 'º' => '']);
    return preg_replace('/[^a-z]/', '', $t);
}

/* Qué columna es cada dato, por su rótulo. Devuelve [] si no es una tabla de anexos. */
function columnasImportAnexos(array $encabezado): array {
    $alias = [
        'anexo'    => ['anexo', 'anexos', 'ext', 'extension'],
        'numero'   => ['numero', 'num', 'telefono', 'fono', 'numerocompleto', 'nro'],
        'nombre'   => ['nombre', 'nombres', 'quien', 'asignado', 'asignadoa', 'usuario', 'responsable'],
        'sucursal' => ['sucursal', 'sede', 'oficina'],
        'correo'   => ['email', 'correo', 'mail', 'correos', 'emails'],
    ];
    $col = [];
    foreach ($encabezado as $letra => $titulo) {
        $r = rotuloImportAnexos((string)$titulo);
        foreach ($alias as $dato => $nombres) {
            if (!isset($col[$dato]) && in_array($r, $nombres, true)) $col[$dato] = $letra;
        }
    }
    /* Sin anexo no sirve; sin nombre ni número tampoco: no sería esta planilla. */
    if (!isset($col['anexo']) || (!isset($col['nombre']) && !isset($col['numero']))) return [];
    return $col;
}

/* Las hojas de un .xlsx como filas [letra => valor], sin librerías. */
function hojasXlsxImportAnexos(string $ruta): array {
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
    $wb = @simplexml_load_string((string)$zip->getFromName('xl/workbook.xml'));
    $rels = @simplexml_load_string((string)$zip->getFromName('xl/_rels/workbook.xml.rels'));
    if (!$wb || !$rels) throw new RuntimeException('El archivo no parece un Excel (.xlsx).');
    $destino = [];
    foreach ($rels->Relationship as $r) $destino[(string)$r['Id']] = (string)$r['Target'];

    $hojas = [];
    foreach ($wb->sheets->sheet as $s) {
        $rid = (string)$s->attributes('r', true)['id'];
        $archivo = 'xl/' . ltrim(preg_replace('#^/?xl/#', '', $destino[$rid] ?? ''), '/');
        $xml = @simplexml_load_string((string)$zip->getFromName($archivo));
        if (!$xml) continue;
        $filas = [];
        foreach ($xml->sheetData->row as $row) {
            $f = [];
            foreach ($row->c as $c) {
                if (!preg_match('/^([A-Z]+)/', (string)$c['r'], $m)) continue;
                $v = (string)$c->v;
                $tipo = (string)$c['t'];
                if ($tipo === 's') $v = $shared[(int)$v] ?? '';
                elseif ($tipo === 'inlineStr') $v = (string)$c->is->t;
                $f[$m[1]] = trim(preg_replace('/\s+/u', ' ', $v));
            }
            $filas[(int)$row['r']] = $f;
        }
        $hojas[(string)$s['name']] = $filas;
    }
    $zip->close();
    return $hojas;
}

/* Un .csv como filas [letra => valor], con ; o , y en UTF-8 o Windows-1252. */
function hojaCsvImportAnexos(string $ruta): array {
    $texto = (string)file_get_contents($ruta);
    if (substr($texto, 0, 3) === "\xEF\xBB\xBF") $texto = substr($texto, 3);
    if (!mb_check_encoding($texto, 'UTF-8')) $texto = mb_convert_encoding($texto, 'UTF-8', 'Windows-1252');
    $primera = strtok($texto, "\n");
    $sep = substr_count((string)$primera, ';') >= substr_count((string)$primera, ',') ? ';' : ',';
    $filas = [];
    $n = 0;
    foreach (preg_split('/\r\n|\n|\r/', $texto) as $linea) {
        $n++;
        if (trim($linea) === '') continue;
        $f = [];
        foreach (str_getcsv($linea, $sep) as $i => $v) {
            $letra = '';
            $k = $i;
            do { $letra = chr(65 + ($k % 26)) . $letra; $k = intdiv($k, 26) - 1; } while ($k >= 0);
            $f[$letra] = trim(preg_replace('/\s+/u', ' ', (string)$v));
        }
        $filas[$n] = $f;
    }
    return ['csv' => $filas];
}

/*
   Lee la planilla y devuelve las filas de anexos, cada una con anexo, numero,
   nombre, sucursal, correo y el número de fila (para avisar).
   Busca en todas las hojas la que tenga la tabla de anexos: el Excel de
   Informática trae primero una hoja "Panel" con listas, y la buena es "Contact".
*/
function leerPlanillaAnexos(string $ruta, string $ext): array {
    $hojas = $ext === 'csv' || $ext === 'txt' ? hojaCsvImportAnexos($ruta) : hojasXlsxImportAnexos($ruta);
    foreach ($hojas as $nombreHoja => $filas) {
        foreach ($filas as $nFila => $f) {
            $col = columnasImportAnexos($f);
            if (!$col) continue;
            /* Esta es la fila de títulos: lo que sigue son los anexos. */
            $salida = [];
            foreach ($filas as $n => $g) {
                if ($n <= $nFila) continue;
                $anexo = preg_replace('/\D/', '', (string)($g[$col['anexo']] ?? ''));
                if ($anexo === '' || strlen($anexo) > 6) continue;
                $salida[] = [
                    'fila'     => $n,
                    'anexo'    => ltrim($anexo, '0') !== '' ? ltrim($anexo, '0') : '0',
                    'numero'   => isset($col['numero']) ? preg_replace('/\D/', '', (string)($g[$col['numero']] ?? '')) : '',
                    'nombre'   => isset($col['nombre']) ? trim((string)($g[$col['nombre']] ?? '')) : '',
                    'sucursal' => isset($col['sucursal']) ? trim((string)($g[$col['sucursal']] ?? '')) : '',
                    'correo'   => isset($col['correo']) ? trim((string)($g[$col['correo']] ?? '')) : '',
                ];
            }
            return ['hoja' => (string)$nombreHoja, 'filas' => $salida];
        }
    }
    throw new RuntimeException('No encontré la tabla de anexos: hace falta una fila de títulos con "Anexo" y "Nombre" o "Número".');
}

/* "LEONARDO ROJAS - Marcelo Vergara" / "A / B / C" -> ['LEONARDO ROJAS', 'Marcelo Vergara'] */
function nombresDeTextoAnexo(string $texto): array {
    $partes = preg_split('#\s*/\s*|\s+-\s+#u', trim($texto));
    $vistos = [];
    foreach ($partes as $p) {
        $p = trim(preg_replace('/\s+/u', ' ', $p), " ,;");
        if ($p === '') continue;
        $vistos[mb_strtolower($p, 'UTF-8')] = $p;
    }
    return array_values($vistos);
}

function correosDeTextoAnexo(string $texto): array {
    $salida = [];
    foreach (preg_split('#[\s/,;]+#u', mb_strtolower($texto, 'UTF-8')) as $c) {
        $c = trim($c, " .,;");
        if ($c !== '' && filter_var($c, FILTER_VALIDATE_EMAIL)) $salida[$c] = true;
    }
    return array_keys($salida);
}

/* Si un nombre es de un puesto y no de una persona. */
function pareceNombreDePuestoAnexo(string $nombre): bool {
    $k = claveNombreAnexo($nombre);
    if ($k === '' || strpos($k, ' ') === false) return true;   // una sola palabra: "Valle"
    $puestos = ['recepcion', 'asistente', 'asistentes', 'jefe', 'jefa', 'sucursal', 'cd', 'bodega', 'porteria',
                'taller', 'ventas', 'sala', 'caja', 'despacho', 'contact', 'central', 'mesa', 'oficina',
                'gerencia', 'informatica', 'guardia', 'casino', 'logistica', 'servicio', 'tecnico', 'reunion',
                'reuniones', 'auditorio', 'corporativo', 'administracion', 'cobranza', 'facturacion', 'grupo'];
    foreach (explode(' ', $k) as $w) if (in_array($w, $puestos, true)) return true;
    return false;
}

/* Para comparar nombres de personas sin pelear con tildes ni mayúsculas. */
function claveNombreAnexo(string $n): string {
    $n = mb_strtolower(trim($n), 'UTF-8');
    $n = strtr($n, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $n));
}

/*
   Junta las filas por anexo (la planilla trae el 500 y el 900 dos veces) y
   decide el estado de cada uno. $nombresUsuarios: claves de los nombres del
   maestro de usuarios activos, para saber si un nombre suelto es una persona o
   un puesto.
*/
function prepararImportacionAnexos(array $filas, array $nombresUsuarios): array {
    $porAnexo = [];
    foreach ($filas as $f) $porAnexo[$f['anexo']][] = $f;

    $salida = [];
    foreach ($porAnexo as $anexo => $grupo) {
        $nombres = [];
        $correos = [];
        $numero = '';
        $sucursal = '';
        $dijoOcupado = false;
        foreach ($grupo as $f) {
            if ($numero === '' && $f['numero'] !== '') $numero = $f['numero'];
            if ($sucursal === '' && $f['sucursal'] !== '') $sucursal = mb_strtoupper($f['sucursal'], 'UTF-8');
            if (strcasecmp(trim($f['nombre']), 'ocupado') === 0) { $dijoOcupado = true; continue; }
            /* "disponible" o "libre" escrito en vez del nombre: está libre. */
            if (in_array(claveNombreAnexo($f['nombre']), ['disponible', 'libre', 'vacio', 'sin asignar'], true)) continue;
            foreach (nombresDeTextoAnexo($f['nombre']) as $n) $nombres[mb_strtolower($n, 'UTF-8')] = $n;
            foreach (correosDeTextoAnexo($f['correo']) as $c) $correos[$c] = true;
        }
        $nombres = array_values($nombres);
        $correos = array_keys($correos);

        /* Compartido: varias personas, o un puesto que usa cualquiera de ahí
           ("Recepcion Calama", "CD Valle Grande", "Valle"). Un nombre suelto es
           puesto si no es de nadie del maestro, no trae correo y además lo parece:
           una sola palabra o una palabra de puesto. "SILVANA SANCHEZ" sin correo
           sigue siendo una persona. */
        $esPuesto = count($nombres) === 1 && !$correos
            && !isset($nombresUsuarios[claveNombreAnexo($nombres[0])])
            && pareceNombreDePuestoAnexo($nombres[0]);
        $compartido = count($nombres) > 1 || $esPuesto;

        $salida[(string)$anexo] = [
            'anexo'      => (string)$anexo,
            'numero'     => $numero,
            'estado'     => ($nombres || $dijoOcupado) ? 'OCUPADO' : 'LIBRE',
            'nombre'     => implode(' / ', $nombres),
            'correos'    => implode(' / ', $correos),
            'sucursal'   => $sucursal,
            'compartido' => $compartido ? 1 : 0,
            'personas'   => count($nombres),
            'repetido'   => count($grupo) > 1 ? array_column($grupo, 'fila') : [],
        ];
    }
    ksort($salida, SORT_NATURAL);
    return $salida;
}

/* Qué cambia en el catálogo con la planilla. */
function compararImportacionAnexos(PDO $pdo, array $nuevos): array {
    $actuales = [];
    foreach ($pdo->query("SELECT * FROM anexos_maestro") as $a) {
        $actuales[numeroAnexo($a['anexo'])] = $a;
    }
    $cambios = [];
    $iguales = 0;
    $nuevosAnexos = 0;
    foreach ($nuevos as $num => $n) {
        $a = $actuales[$num] ?? null;
        if (!$a) {
            $cambios[] = ['anexo' => $num, 'tipo' => 'nuevo', 'antes' => null, 'ahora' => $n, 'que' => ['anexo nuevo']];
            $nuevosAnexos++;
            continue;
        }
        $que = [];
        if (preg_replace('/\D/', '', (string)($a['numero'] ?? '')) !== $n['numero'] && $n['numero'] !== '') $que[] = 'número';
        if (strtoupper(trim((string)$a['estado_excel'])) !== $n['estado']) $que[] = 'estado';
        if (claveNombreAnexo((string)$a['nombre_excel']) !== claveNombreAnexo($n['nombre'])) $que[] = 'quién lo usa';
        if ($n['sucursal'] !== '' && mb_strtoupper(trim((string)$a['sucursal']), 'UTF-8') !== $n['sucursal']) $que[] = 'sucursal';
        if ((int)($a['compartido'] ?? 0) !== (int)$n['compartido']) $que[] = 'compartido';
        if (trim((string)($a['correos'] ?? '')) !== $n['correos']) $que[] = 'correos';
        if ($que === ['correos']) { $iguales++; $cambios[] = ['anexo' => $num, 'tipo' => 'silencioso', 'antes' => $a, 'ahora' => $n, 'que' => $que]; continue; }
        if (!$que) { $iguales++; continue; }
        $cambios[] = ['anexo' => $num, 'tipo' => 'cambia', 'antes' => $a, 'ahora' => $n, 'que' => $que];
    }
    $noVienen = array_values(array_diff(array_keys($actuales), array_map('strval', array_keys($nuevos))));
    sort($noVienen, SORT_NATURAL);
    return [
        'cambios'   => $cambios,
        'cambian'   => count(array_filter($cambios, fn($c) => $c['tipo'] === 'cambia')),
        'nuevos'    => $nuevosAnexos,
        'iguales'   => $iguales,
        'no_vienen' => $noVienen,
        'compartidos' => count(array_filter($nuevos, fn($n) => $n['compartido'])),
        'repetidos' => array_values(array_filter(array_map(fn($n) => $n['repetido'] ? ['anexo' => $n['anexo'], 'filas' => $n['repetido']] : null, $nuevos))),
    ];
}

/* Deja el catálogo igual a la planilla. La MAC y la observación no se tocan. */
function aplicarImportacionAnexos(PDO $pdo, array $nuevos): array {
    $actualizados = 0;
    $agregados = 0;
    $pdo->beginTransaction();
    try {
        $buscar = $pdo->prepare("SELECT id FROM anexos_maestro WHERE CAST(TRIM(COALESCE(anexo, '')) AS UNSIGNED) = CAST(? AS UNSIGNED) LIMIT 1");
        $actualizar = $pdo->prepare("
            UPDATE anexos_maestro
               SET numero = ?, estado_excel = ?, nombre_excel = ?, correos = ?, compartido = ?,
                   sucursal = CASE WHEN ? <> '' THEN ? ELSE sucursal END,
                   fecha_importacion = NOW(), actualizado_en = NOW()
             WHERE id = ?");
        $agregar = $pdo->prepare("
            INSERT INTO anexos_maestro (anexo, numero, estado_excel, nombre_excel, correos, compartido, sucursal, observacion, fecha_importacion, actualizado_en)
            VALUES (?, ?, ?, ?, ?, ?, ?, NULL, NOW(), NOW())");
        foreach ($nuevos as $n) {
            $buscar->execute([$n['anexo']]);
            $id = $buscar->fetchColumn();
            $numero = $n['numero'] !== '' ? $n['numero'] : null;
            if ($id) {
                $actualizar->execute([$numero, $n['estado'], $n['nombre'], $n['correos'], $n['compartido'],
                                      $n['sucursal'], $n['sucursal'], (int)$id]);
                $actualizados++;
            } else {
                $agregar->execute([$n['anexo'], $numero, $n['estado'], $n['nombre'], $n['correos'], $n['compartido'], $n['sucursal']]);
                $agregados++;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['actualizados' => $actualizados, 'agregados' => $agregados];
}

/*
   ENLAZAR EL CATÁLOGO CON LAS FICHAS DE USUARIOS

   La planilla dice quién usa cada anexo; la ficha de cada persona en Usuarios
   tiene su campo "anexo". Esto deja las fichas iguales a la planilla, para que
   un anexo libre sea libre de verdad en todas las pantallas y el que se entrega
   quede a nombre de alguien.

   Solo los anexos de UNA persona van a las fichas. Un compartido (una recepción,
   los asistentes de una sucursal) no es de nadie en particular: va enlazado a su
   sucursal, y basta con que el catálogo diga una de las sucursales del sistema.

   A cada persona se la reconoce por su correo y, si no, por su nombre. Si hay
   dos fichas con el mismo correo o nombre, vale la que ya tiene ese anexo; si
   ninguna lo tiene no se adivina: se avisa.

   Lo que se propone (cada cosa se puede desmarcar antes de aplicar):
     pon   a la persona se le pone su anexo. Si es de una sola persona y otra
           ficha lo tenía, a esa otra se le quita.
     cat   la planilla lo tenía libre, o no decía de quién, pero en Usuarios ya
           lo tiene alguien (se lo dieron después): el catálogo queda a su nombre.
     suc   un compartido sin sucursal cuyo nombre la dice ("Recepcion Calama"):
           queda en esa sucursal.
   Y lo que solo se avisa, para resolverlo a mano: nombres de la planilla que no
   están en Usuarios o están bloqueados, fichas repetidas, personas en dos anexos
   propios, anexos que alguien tiene en su ficha y la planilla da a otro, y
   compartidos sin una sucursal del sistema.
*/

/* Las sucursales del sistema: Casa Matriz y las del maestro de sucursales. */
function sucursalesOficialesAnexos(PDO $pdo): array {
    $lista = ['Casa Matriz'];
    try {
        foreach ($pdo->query("SELECT nombre FROM sucursales ORDER BY orden, nombre")->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $n = trim((string)$n);
            if ($n !== '' && !in_array(claveNombreAnexo($n), array_map('claveNombreAnexo', $lista), true)) $lista[] = $n;
        }
    } catch (Throwable $e) {
        /* Sin el maestro de sucursales queda Casa Matriz. */
    }
    return $lista;
}

/* La sucursal del sistema que corresponde a lo que dice el catálogo: "CD VALLE
   GRANDE" es Valle Grande y "COQUIMBO / LA SERENA" es La Serena. '' si no es
   ninguna. */
function sucursalDelAnexo(string $texto, array $oficiales): string {
    $t = ' ' . claveNombreAnexo($texto) . ' ';
    if (trim($t) === '') return '';
    $mejor = '';
    foreach ($oficiales as $s) {
        $k = claveNombreAnexo($s);
        if ($k !== '' && strpos($t, ' ' . $k . ' ') !== false && strlen($k) > strlen(claveNombreAnexo($mejor))) $mejor = $s;
    }
    return $mejor;
}

/* "44-db-d2-64-ea-59" y "44:DB:D2:64:EA:59" son la misma MAC. */
function macClaveAnexos(string $mac): string {
    return strtoupper(preg_replace('/[^0-9a-f]/i', '', $mac));
}

/* Si el nombre de la planilla es el de esta ficha: al menos dos palabras en
   común ("Maryel Sanchez" y "Maryel Sanchez Santis"), perdonando una letra en
   las palabras largas ("Fuentealva" y "Fuentealba", "Cristian" y "Christian").
   Con $comunes, una de las palabras en común tiene que ser poco común: "María
   José" sola no dice quién es; "Hervas" sí. */
function nombreCalzaAnexos(string $nombreFicha, string $nombrePlanilla, array $comunes = []): bool {
    $sobran = ['de', 'del', 'la', 'las', 'los', 'y'];
    $palabras = fn($n) => array_values(array_filter(explode(' ', claveNombreAnexo($n)),
                                                    fn($w) => strlen($w) > 1 && !in_array($w, $sobran, true)));
    $a = $palabras($nombreFicha);
    $b = $palabras($nombrePlanilla);
    $iguales = 0;
    $rara = false;
    $usadas = [];
    foreach ($b as $wb) {
        foreach ($a as $i => $wa) {
            if (isset($usadas[$i])) continue;
            if ($wa === $wb || (strlen($wa) >= 5 && strlen($wb) >= 5 && levenshtein($wa, $wb) <= 1)) {
                $usadas[$i] = true;
                $iguales++;
                if (!isset($comunes[$wa])) $rara = true;
                break;
            }
        }
    }
    return $iguales >= 2 && (!$comunes || $rara);
}

function planEnlaceAnexos(PDO $pdo): array {
    asegurarColumnasAnexos($pdo);

    $usuarios = [];
    $porCorreo = [];   // correo => [rut]   solo activos
    $porNombre = [];   // clave  => [rut]   solo activos
    $bloqueado = [];   // clave del nombre => nombre, de los bloqueados
    $tienen = [];      // anexo => [rut]    activos y bloqueados
    $porMac = [];      // mac   => [rut]    activos y bloqueados
    foreach ($pdo->query("SELECT rut, TRIM(COALESCE(nombre, '')) nombre, LOWER(TRIM(COALESCE(correo, ''))) correo,
                                 TRIM(COALESCE(anexo, '')) anexo, TRIM(COALESCE(mac_celular, '')) mac,
                                 LOWER(TRIM(COALESCE(bloqueado, ''))) bloqueado
                            FROM usuarios WHERE TRIM(COALESCE(nombre, '')) <> ''") as $u) {
        $r = (string)$u['rut'];
        $u['rut'] = $r;
        $u['num'] = numeroAnexo($u['anexo']);
        /* La misma regla de todo el sistema: activo si no dice que está bloqueado. */
        $u['activo'] = in_array($u['bloqueado'], ['', 'no', '0', 'activo'], true);
        $usuarios[$r] = $u;
        if ($u['num'] !== '') $tienen[$u['num']][] = $r;
        if (($m = macClaveAnexos($u['mac'])) !== '') $porMac[$m][] = $r;
        if ($u['activo']) {
            if ($u['correo'] !== '') $porCorreo[$u['correo']][] = $r;
            $porNombre[claveNombreAnexo($u['nombre'])][] = $r;
        } else {
            $bloqueado[claveNombreAnexo($u['nombre'])] = $u['nombre'];
        }
    }

    $cat = [];
    foreach ($pdo->query("SELECT * FROM anexos_maestro") as $a) {
        $n = numeroAnexo($a['anexo']);
        if ($n !== '') $cat[$n] = $a;
    }
    ksort($cat, SORT_NATURAL);
    $esCompartido = fn($n) => isset($cat[$n]) && (int)$cat[$n]['compartido'] === 1;

    /* De varias fichas, la que ya tiene el anexo; si no, la única cuyo correo
       trae la planilla. Si no se puede saber, null. */
    $elegir = function (array $ruts, string $num, array $correos) use (&$usuarios): ?string {
        $ruts = array_values(array_unique($ruts));
        if (count($ruts) === 1) return $ruts[0];
        foreach ($ruts as $r) if ($usuarios[$r]['num'] === $num) return $r;
        $conCorreo = array_values(array_filter($ruts, fn($r) => in_array($usuarios[$r]['correo'], $correos, true)));
        return count($conCorreo) === 1 ? $conCorreo[0] : null;
    };
    $esElNombre = fn(string $r, string $n) => claveNombreAnexo($usuarios[$r]['nombre']) === claveNombreAnexo($n)
                                              || nombreCalzaAnexos($usuarios[$r]['nombre'], $n);
    /* Las palabras que están en el nombre de muchas personas activas (María,
       José, Gonzalez): con solo esas no se reconoce a nadie. */
    $cuantas = [];
    foreach ($usuarios as $u) {
        if (!$u['activo']) continue;
        foreach (array_unique(explode(" ", claveNombreAnexo($u['nombre']))) as $w) $cuantas[$w] = ($cuantas[$w] ?? 0) + 1;
    }
    $comunes = array_filter($cuantas, fn($c) => $c >= 4);
    /* Las fichas, activas o bloqueadas, cuyo nombre se parece. Un puesto
       ("Portería Santa Rosa") no se busca por parecido: calzaría con cualquier
       ficha de esa sucursal. */
    $parecidos = function (string $n, bool $activos) use (&$usuarios, $comunes): array {
        if (pareceNombreDePuestoAnexo($n)) return [];
        $salida = [];
        foreach ($usuarios as $r => $u) if ($u['activo'] === $activos && nombreCalzaAnexos($u['nombre'], $n, $comunes)) $salida[] = (string)$r;
        return $salida;
    };
    $nombresDe = fn(array $ruts) => array_map(fn($x) => $usuarios[$x]['nombre'] . ($usuarios[$x]['correo'] !== '' ? ' (' . $usuarios[$x]['correo'] . ')' : ''), $ruts);

    $avisos = ['sin_ficha' => [], 'bloqueados' => [], 'repetidas' => [], 'dos_anexos' => [], 'otra_persona' => [], 'fuera' => [], 'sin_sucursal' => [], 'varios' => []];
    $deQuien = [];   // rut => [anexo => compartido]
    $acciones = [];
    $oficiales = sucursalesOficialesAnexos($pdo);

    foreach ($cat as $num => $a) {
        $num = (string)$num;
        $nombres = nombresDeTextoAnexo((string)$a['nombre_excel']);
        $correos = correosDeTextoAnexo((string)$a['correos']);
        $comp = (int)$a['compartido'] === 1;
        /* Un compartido no va a las fichas de quienes lo usan: va enlazado a su
           sucursal. Solo se avisa si el catálogo no dice una del sistema. */
        if ($comp) {
            $sucCat = trim((string)$a['sucursal']);
            if (sucursalDelAnexo($sucCat, $oficiales) === '') {
                /* Si no dice la sucursal pero su nombre sí ("Recepcion Calama"), se
                   propone ponérsela. Si tampoco, se avisa. */
                $sucNombre = $sucCat === '' ? sucursalDelAnexo((string)$a['nombre_excel'], $oficiales) : '';
                if ($sucNombre !== '') {
                    $acciones[] = [
                        'clave'  => 'suc:' . $num . ':' . $sucNombre,
                        'tipo'   => 'suc',
                        'rut'    => '',
                        'nombre' => trim((string)$a['nombre_excel']),
                        'antes'  => '',
                        'anexo'  => $num,
                        'compartido' => true,
                        'sucursal' => $sucNombre,
                    ];
                } else {
                    $avisos['sin_sucursal'][] = ['anexo' => $num, 'nombre' => $sucCat !== '' ? 'dice «' . $sucCat . '»' : 'no dice sucursal'];
                }
            }
            continue;
        }
        $varios = count($nombres) > 1;
        $hallados = [];

        foreach ($correos as $c) {
            $ruts = $porCorreo[$c] ?? [];
            /* Con varias personas en el anexo los correos no vienen en el orden de los
               nombres, y algunos son la casilla de la sucursal (asistente1ccp,
               bodegavina) que en Usuarios es de otra persona: la ficha del correo vale
               solo si su nombre es uno de los de la planilla. */
            if ($varios) $ruts = array_values(array_filter($ruts, function ($r) use ($nombres, $esElNombre) {
                foreach ($nombres as $n) if ($esElNombre((string)$r, $n)) return true;
                return false;
            }));
            if (!$ruts) continue;
            $r = $elegir($ruts, $num, $correos);
            if ($r !== null) $hallados[$r] = true;
            else $avisos['repetidas'][] = ['anexo' => $num, 'dato' => $c, 'fichas' => $nombresDe($ruts)];
        }
        foreach ($nombres as $n) {
            foreach (array_keys($hallados) as $r) if ($esElNombre((string)$r, $n)) continue 2;
            /* Un solo nombre y ya se encontró a alguien por el correo: es esa persona,
               aunque esté escrito distinto. */
            if (!$varios && $hallados) continue;
            $ruts = $porNombre[claveNombreAnexo($n)] ?? $parecidos($n, true);
            if ($ruts) {
                $r = $elegir($ruts, $num, $correos);
                if ($r !== null) $hallados[$r] = true;
                else $avisos['repetidas'][] = ['anexo' => $num, 'dato' => $n, 'fichas' => $nombresDe($ruts)];
                continue;
            }
            /* "Asistentes Antofagasta", "Recepcion Calama": un puesto, no alguien. */
            if ($correos === [] && pareceNombreDePuestoAnexo($n)) continue;
            $bloq = $parecidos($n, false);
            if ($bloq) $avisos['bloqueados'][] = ['anexo' => $num, 'nombre' => $usuarios[$bloq[0]]['nombre']];
            else $avisos['sin_ficha'][] = ['anexo' => $num, 'nombre' => $n];
        }
        /* Un anexo "de una persona" que en la planilla usan varias (MARKETING con
           dos correos) en realidad es compartido: no se le da a nadie, se avisa. */
        if (count($hallados) > 1) {
            $avisos['varios'][] = ['anexo' => $num, 'nombre' => trim((string)$a['nombre_excel']) . ': '
                . implode(', ', array_map(fn($r) => $usuarios[$r]['nombre'], array_keys($hallados)))];
            continue;
        }
        foreach (array_keys($hallados) as $r) $deQuien[(string)$r][$num] = $comp;
    }

    /* Qué anexo queda en la ficha de cada uno: si ya tiene uno de los que le da
       la planilla, ese. */
    $nuevo = [];     // rut => anexo
    foreach ($deQuien as $r => $anexos) {
        $r = (string)$r;   // PHP vuelve número las claves con dígitos
        $u = $usuarios[$r];
        $propios = array_map('strval', array_keys($anexos));
        $elegido = in_array($u['num'], $propios, true) ? $u['num'] : $propios[0];
        if (count($propios) > 1) $avisos['dos_anexos'][] = ['nombre' => $u['nombre'], 'anexos' => $propios, 'queda' => $elegido];
        if ($elegido !== $u['num']) $nuevo[$r] = $elegido;
    }

    /* Con quién queda cada anexo después de los cambios. */
    $quedaCon = function (string $num) use (&$tienen, &$nuevo): array {
        $con = [];
        foreach ($tienen[$num] ?? [] as $r) if (!isset($nuevo[$r])) $con[] = $r;
        foreach ($nuevo as $r => $n) if ($n === $num) $con[] = $r;
        return $con;
    };

    foreach ($nuevo as $r => $num) {
        $r = (string)$r;
        $u = $usuarios[$r];
        $comp = $esCompartido($num);
        /* Un anexo propio es de una sola persona: el que lo tenía y no se mueve a
           otro, lo pierde. */
        $quitar = [];
        if (!$comp) foreach ($tienen[$num] ?? [] as $otro) if ($otro !== $r && !isset($nuevo[$otro])) $quitar[] = $otro;

        /* La MAC del teléfono va con el anexo propio, si ninguna otra ficha la tiene.
           Si cambia de anexo y no hay MAC nueva, la vieja ya no es de su teléfono. */
        $macCat = trim((string)$cat[$num]['mac']);
        $mac = $u['num'] !== '' ? '' : $u['mac'];
        $notaMac = '';
        if (!$comp && $macCat !== '') {
            $otros = array_diff($porMac[macClaveAnexos($macCat)] ?? [], [$r], $quitar);
            if (!$otros) $mac = $macCat;
            else $notaMac = 'La MAC ' . $macCat . ' ya está en la ficha de ' . $usuarios[reset($otros)]['nombre'] . '.';
        }

        $acciones[] = [
            'clave'  => 'pon:' . $r . ':' . $num,
            'tipo'   => $u['num'] === '' ? 'pon' : 'cambia',
            'rut'    => $r,
            'nombre' => $u['nombre'],
            'antes'  => $u['num'],
            'anexo'  => $num,
            'compartido' => $comp,
            'sucursal' => trim((string)$cat[$num]['sucursal']),
            'mac'    => $mac,
            'mac_antes' => $u['mac'],
            'nota_mac' => $notaMac,
            'quitar' => array_map(fn($x) => ['rut' => $x, 'nombre' => $usuarios[$x]['nombre'],
                                             'activo' => $usuarios[$x]['activo']], $quitar),
        ];
    }

    /* Lo que tiene alguien en su ficha y la planilla no se lo da. */
    foreach ($tienen as $num => $ruts) {
        $num = (string)$num;
        foreach ($ruts as $r) {
            $u = $usuarios[$r];
            if (!$u['activo'] || isset($nuevo[$r]) || isset($deQuien[$r][$num])) continue;
            if (!isset($cat[$num])) { $avisos['fuera'][] = ['anexo' => $num, 'nombre' => $u['nombre']]; continue; }
            if ($esCompartido($num)) continue;   // una recepción: la usa cualquiera
            /* Se lo dan a otra persona en este mismo enlace: ya sale en esa fila. */
            $seLoDan = false;
            foreach ($nuevo as $n) if ($n === $num) $seLoDan = true;
            if ($seLoDan) continue;
            $dice = trim((string)$cat[$num]['nombre_excel']);
            if ($dice === '') {
                /* La planilla lo tiene libre o sin dueño: lo dieron después. Si lo
                   tiene una sola ficha, el catálogo queda a su nombre. */
                if (count($quedaCon($num)) !== 1) continue;
                $acciones[] = [
                    'clave'  => 'cat:' . $num . ':' . $r,
                    'tipo'   => 'cat',
                    'rut'    => $r,
                    'nombre' => $u['nombre'],
                    'correo' => $u['correo'],
                    'antes'  => strtoupper(trim((string)$cat[$num]['estado_excel'])) === 'LIBRE' ? 'libre' : 'sin dueño',
                    'anexo'  => $num,
                    'compartido' => false,
                    'sucursal' => trim((string)$cat[$num]['sucursal']),
                ];
            } else {
                $avisos['otra_persona'][] = ['anexo' => $num, 'nombre' => $u['nombre'], 'planilla' => $dice];
            }
        }
    }

    /* Primero lo que cambia algo que ya estaba (un cambio de anexo, el catálogo),
       para que se vea antes de aplicar; después lo que solo se completa. */
    $orden = ['cambia' => 0, 'cat' => 1, 'suc' => 2, 'pon' => 3];
    usort($acciones, fn($x, $y) => ($orden[$x['tipo']] <=> $orden[$y['tipo']])
                                    ?: strnatcmp($x['anexo'], $y['anexo']) ?: strcmp($x['nombre'], $y['nombre']));

    $bien = 0;
    foreach (array_keys($deQuien) as $r) if (!isset($nuevo[$r])) $bien++;
    return ['acciones' => $acciones, 'avisos' => $avisos, 'ya_estan' => $bien, 'personas' => count($deQuien)];
}

/*
   Aplica lo marcado. Se vuelve a armar el plan con los datos de este momento y se
   hace solo lo que siga ahí: si algo cambió entre la revisión y el clic, eso no
   se toca. Solo se escriben el anexo y la MAC de cada ficha —nunca la ficha
   entera— y antes se deja un respaldo de cómo estaban.
*/
function aplicarEnlaceAnexos(PDO $pdo, array $claves): array {
    $plan = planEnlaceAnexos($pdo);
    $marcadas = array_flip(array_map('strval', $claves));
    $hacer = array_values(array_filter($plan['acciones'], fn($a) => isset($marcadas[$a['clave']])));
    $hecho = ['pon' => 0, 'cambia' => 0, 'cat' => 0, 'suc' => 0, 'quitados' => 0, 'ya_no' => count($marcadas) - count($hacer)];
    if (!$hacer) return $hecho;

    /* Cómo estaban, para poder volver atrás a mano si hiciera falta. */
    $ruts = [];
    foreach ($hacer as $a) {
        if ($a['rut'] !== '') $ruts[$a['rut']] = true;
        foreach ($a['quitar'] ?? [] as $q) $ruts[$q['rut']] = true;
    }
    $fichas = [];
    if ($ruts) {
        $marcas = implode(',', array_fill(0, count($ruts), '?'));
        $st = $pdo->prepare("SELECT rut, nombre, anexo, mac_celular FROM usuarios WHERE rut IN ($marcas)");
        $st->execute(array_keys($ruts));
        $fichas = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    $respaldo = ['fecha' => date('Y-m-d H:i:s'), 'usuarios' => $fichas,
                 'catalogo' => $pdo->query("SELECT id, anexo, estado_excel, nombre_excel, correos, sucursal FROM anexos_maestro")->fetchAll(PDO::FETCH_ASSOC)];
    /* En la base y no en un archivo: la carpeta del sistema se puede abrir desde el navegador. */
    $pdo->exec("CREATE TABLE IF NOT EXISTS anexos_enlace_respaldo (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    fecha DATETIME NOT NULL,
                    datos LONGTEXT NOT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->prepare("INSERT INTO anexos_enlace_respaldo (fecha, datos) VALUES (NOW(), ?)")
        ->execute([json_encode($respaldo, JSON_UNESCAPED_UNICODE)]);

    $pdo->beginTransaction();
    try {
        $poner = $pdo->prepare("UPDATE usuarios SET anexo = ?, mac_celular = ? WHERE rut = ?");
        $quitar = $pdo->prepare("UPDATE usuarios SET anexo = '', mac_celular = '' WHERE rut = ?
                                   AND CAST(TRIM(COALESCE(anexo, '')) AS UNSIGNED) = CAST(? AS UNSIGNED)");
        $sucursal = $pdo->prepare("UPDATE anexos_maestro SET sucursal = ?, actualizado_en = NOW()
                                    WHERE CAST(TRIM(COALESCE(anexo, '')) AS UNSIGNED) = CAST(? AS UNSIGNED)");
        $catalogo = $pdo->prepare("UPDATE anexos_maestro SET estado_excel = 'OCUPADO', nombre_excel = ?, correos = ?, actualizado_en = NOW()
                                    WHERE CAST(TRIM(COALESCE(anexo, '')) AS UNSIGNED) = CAST(? AS UNSIGNED)");
        foreach ($hacer as $a) {
            if ($a['tipo'] === 'cat') {
                $catalogo->execute([$a['nombre'], $a['correo'], $a['anexo']]);
                $hecho['cat']++;
                continue;
            }
            if ($a['tipo'] === 'suc') {
                /* En mayúsculas, como vienen las de la planilla. */
                $sucursal->execute([mb_strtoupper($a['sucursal'], 'UTF-8'), $a['anexo']]);
                $hecho['suc']++;
                continue;
            }
            $poner->execute([$a['anexo'], $a['mac'], $a['rut']]);
            $hecho[$a['tipo']]++;
            foreach ($a['quitar'] as $q) {
                $quitar->execute([$q['rut'], $a['anexo']]);
                $hecho['quitados'] += $quitar->rowCount();
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return $hecho;
}

/*
   ENTREGAR UN ANEXO LIBRE DESDE EL LISTADO

   A una persona: queda en su ficha de Usuarios (solo el anexo y la MAC, nunca la
   ficha entera) y el catálogo a su nombre. Si tenía otro anexo propio, ese queda
   libre. A una sucursal: queda compartido, con el nombre del puesto.
   Si viene la MAC del teléfono, queda en el catálogo (y en la ficha de la
   persona); no puede ser la de otro anexo.

   Solo se entrega un anexo libre: si alguien lo tomó entre que se cargó la lista
   y el clic, no se pisa. Devuelve el aviso para mostrar.
*/
function entregarAnexoDesdeCatalogo(PDO $pdo, int $id, string $rut, string $sucursal, string $puesto = '', string $mac = ''): string {
    asegurarColumnasAnexos($pdo);
    $st = $pdo->prepare("SELECT * FROM anexos_maestro WHERE id = ?");
    $st->execute([$id]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a) throw new RuntimeException('Ese anexo ya no está en el catálogo.');
    $num = numeroAnexo($a['anexo']);

    $quien = quienTieneElAnexo($pdo, $num);
    if ($quien !== '' || trim((string)$a['nombre_excel']) !== '' || strtoupper(trim((string)$a['estado_excel'])) === 'OCUPADO') {
        throw new RuntimeException('El anexo ' . $num . ' ya no está libre' . ($quien !== '' ? ': lo tiene ' . $quien : '') . '. Recarga la lista.');
    }

    /* La MAC escrita al asignar: 12 letras o números, y que no sea la de otro anexo.
       Si es la que el anexo ya tenía en el catálogo no se bloquea —viene así de
       antes—: se asigna igual y se avisa que está repetida, para revisarla. */
    $macNueva = '';
    $avisoMac = '';
    if (trim($mac) !== '') {
        $clave = macClaveAnexos($mac);
        if (strlen($clave) !== 12 || !ctype_xdigit($clave)) {
            throw new RuntimeException('La MAC tiene que tener 12 letras o números, como 44:DB:D2:64:E9:D8.');
        }
        $macNueva = implode(':', str_split($clave, 2));
        $otro = $pdo->prepare("SELECT anexo FROM anexos_maestro WHERE id <> ?
                                 AND UPPER(REPLACE(REPLACE(REPLACE(COALESCE(mac, ''), ':', ''), '-', ''), ' ', '')) = ? LIMIT 1");
        $otro->execute([$id, $clave]);
        $deOtro = (string)($otro->fetchColumn() ?: '');
        $yaEraSuya = macClaveAnexos((string)$a['mac']) === $clave;
        if ($deOtro !== '' && !$yaEraSuya) {
            throw new RuntimeException('La MAC ' . $macNueva . ' ya está en el anexo ' . numeroAnexo($deOtro) . '. Revisa la etiqueta del teléfono.');
        }
        if ($deOtro !== '') {
            $avisoMac = ' Ojo: la MAC ' . $macNueva . ' también está en el anexo ' . numeroAnexo($deOtro) . '; revisa cuál de los dos está mal.';
        }
        $pdo->prepare("UPDATE anexos_maestro SET mac = ? WHERE id = ?")->execute([$macNueva, $id]);
        $a['mac'] = $macNueva;
    }

    /* ---------- A una sucursal: compartido ---------- */
    if ($rut === '') {
        $oficial = '';
        foreach (sucursalesOficialesAnexos($pdo) as $s) if (claveNombreAnexo($s) === claveNombreAnexo($sucursal)) $oficial = $s;
        if ($oficial === '') throw new RuntimeException('Elige a una persona o una sucursal de la lista.');
        $puesto = trim(preg_replace('/\s+/u', ' ', $puesto));
        if ($puesto === '') $puesto = 'Recepción ' . $oficial;
        $pdo->prepare("UPDATE anexos_maestro
                          SET estado_excel = 'OCUPADO', nombre_excel = ?, correos = '', compartido = 1, sucursal = ?, actualizado_en = NOW()
                        WHERE id = ?")
            ->execute([mb_substr($puesto, 0, 190, 'UTF-8'), mb_strtoupper($oficial, 'UTF-8'), $id]);
        return 'Anexo ' . $num . ' asignado a la sucursal ' . $oficial . '.' . $avisoMac;
    }

    /* ---------- A una persona ---------- */
    $st = $pdo->prepare("SELECT rut, TRIM(nombre) nombre, LOWER(TRIM(COALESCE(correo, ''))) correo, TRIM(COALESCE(sucursal, '')) sucursal,
                                TRIM(COALESCE(anexo, '')) anexo, TRIM(COALESCE(mac_celular, '')) mac
                           FROM usuarios
                          WHERE rut = ? AND TRIM(COALESCE(nombre, '')) <> ''
                            AND (bloqueado IS NULL OR TRIM(bloqueado) = '' OR LOWER(TRIM(bloqueado)) IN ('no', '0', 'activo'))");
    $st->execute([$rut]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) throw new RuntimeException('Esa persona no está activa en Usuarios.');
    $antes = numeroAnexo($u['anexo']);

    /* La MAC del teléfono va con el anexo, si ninguna otra ficha la tiene. Si
       cambia de anexo y no hay MAC nueva, la vieja ya no es de su teléfono. */
    $macCat = trim((string)$a['mac']);
    $mac = $antes !== '' ? '' : $u['mac'];
    $notaMac = '';
    if ($macCat !== '') {
        $otro = $pdo->prepare("SELECT TRIM(nombre) FROM usuarios WHERE rut <> ?
                                 AND UPPER(REPLACE(REPLACE(REPLACE(COALESCE(mac_celular, ''), ':', ''), '-', ''), ' ', '')) = ? LIMIT 1");
        $otro->execute([$rut, macClaveAnexos($macCat)]);
        $deOtro = (string)($otro->fetchColumn() ?: '');
        if ($deOtro === '') $mac = $macCat;
        else $notaMac = ' La MAC del aparato no se le puso: está en la ficha de ' . $deOtro . '.';
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE usuarios SET anexo = ?, mac_celular = ? WHERE rut = ?")->execute([$num, $mac, $rut]);
        $pdo->prepare("UPDATE anexos_maestro
                          SET estado_excel = 'OCUPADO', nombre_excel = ?, correos = ?, compartido = 0,
                              sucursal = CASE WHEN TRIM(COALESCE(sucursal, '')) = '' THEN ? ELSE sucursal END,
                              actualizado_en = NOW()
                        WHERE id = ?")
            ->execute([$u['nombre'], $u['correo'], mb_strtoupper($u['sucursal'], 'UTF-8'), $id]);

        /* El que tenía antes: si era propio y el catálogo lo tenía a su nombre (o a
           nombre de nadie), queda libre para otro. */
        $soltado = '';
        if ($antes !== '' && $antes !== $num) {
            $v = $pdo->prepare("SELECT id, nombre_excel, correos, compartido FROM anexos_maestro
                                 WHERE CAST(TRIM(COALESCE(anexo, '')) AS UNSIGNED) = CAST(? AS UNSIGNED) LIMIT 1");
            $v->execute([$antes]);
            $viejo = $v->fetch(PDO::FETCH_ASSOC);
            if ($viejo && (int)$viejo['compartido'] !== 1 && quienTieneElAnexo($pdo, $antes) === '') {
                $dice = trim((string)$viejo['nombre_excel']);
                $eraSuyo = $dice === '' || claveNombreAnexo($dice) === claveNombreAnexo($u['nombre'])
                           || nombreCalzaAnexos($u['nombre'], $dice)
                           || ($u['correo'] !== '' && in_array($u['correo'], correosDeTextoAnexo((string)$viejo['correos']), true));
                if ($eraSuyo) {
                    $pdo->prepare("UPDATE anexos_maestro SET estado_excel = 'LIBRE', nombre_excel = '', correos = '', actualizado_en = NOW() WHERE id = ?")
                        ->execute([(int)$viejo['id']]);
                    $soltado = $antes;
                }
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    return 'Anexo ' . $num . ' asignado a ' . $u['nombre'] . '.'
         . ($antes !== '' && $antes !== $num ? ' Dejó el ' . $antes . ($soltado !== '' ? ', que queda libre.' : '.') : '')
         . ($mac !== '' && $mac === $macCat ? ' En su ficha quedó también la MAC del teléfono.' : '')
         . $notaMac . $avisoMac;
}
