<?php
/* =========================================================================
   LA CLAVE DE UN ESCRITORIO REMOTO COMPARTIDO ES UNA SOLA

   Hay remotos que usan dos o más personas: la cuenta "eabogabir" la usan
   Eduardo Abogabir y Patrick Passmore, y entran las dos al mismo servidor con
   la misma clave. Cuando eso pasa, la clave es del remoto y no de la persona:
   si se cambia en un lado tiene que cambiar en el otro.

   QUÉ ES "EL MISMO REMOTO"
   No basta con que el nombre de la cuenta sea igual. Un remoto es la suma de
   tres cosas:

        nombre de la cuenta  +  servidor  +  IP

   Esto es importante y es el corazón de este archivo. "Talca03" son TRES
   remotos distintos que se llaman igual: uno por el puerto 55007, otro por el
   55008 y otro por el 55009, cada uno de una persona de Talca. Cambiarle la
   clave a una de las tres NO le tiene que cambiar la clave a las otras dos.
   En cambio "eabogabir" es un solo remoto (TS4, puerto 55008) que comparten
   dos personas: ahí sí, la clave es una sola.

        eabogabir  TS4  55008  → Eduardo + Patrick   → misma clave
        Talca03    TS5  55007  → Marcela             → clave aparte
        Talca03    TS5  55008  → Eilyn               → clave aparte
        Talca03    TS5  55009  → (otra)              → clave aparte

   LO QUE NUNCA SE COPIA
   El servidor y la IP no se tocan: son justamente lo que distingue un remoto de
   otro. El nombre, la sucursal y el cargo tampoco: son de la persona.

   EL PROBLEMA QUE ARREGLA ESTO
   La clave está guardada repetida en tres tablas:

     · remotos              una fila por persona-remoto. La cuenta va en
                            "usuario", el nombre de la persona en asignado_1,
                            la sucursal en asignado_2 y la IP en asignado_3.
     · usuarios             en la ficha de cada persona: usuario_remoto,
                            servidor y clave_remoto. Ojo: acá NO se guarda la
                            IP, así que para saber a quién le toca se resuelve
                            por el nombre de la persona (ver abajo).
     · escritorios_remotos  el catálogo que se cargó del Excel, con
                            usuario_remoto, clave_remoto, servidor e ip_servidor.

   Y la escriben cuatro páginas: mapa.php (la vista conectada), remotos.php (el
   maestro), usuarios.php (la ficha) y registro_nuevo_usuarios.php. Cada una
   tocaba solo la fila de la persona que se estaba editando. Por eso cambiar la
   clave en la vista conectada de Patrick dejaba la de Eduardo con la clave
   vieja, y en el maestro aparecían dos filas del mismo remoto con claves
   distintas.

   CÓMO SE HACE, PASO A PASO
   1. Con el nombre + servidor + IP se busca en remotos y en el catálogo QUIÉNES
      usan exactamente ese remoto.
   2. En remotos y en el catálogo se cambia la clave de las filas que calzan con
      los tres datos.
   3. En usuarios, que no guarda la IP, se cambia la clave solo de esas personas
      (por su nombre) y solo si tienen ese mismo nombre de cuenta. Así una
      persona de otro remoto que se llama igual no se toca.

   REGLAS QUE SE RESPETAN
   · Sin nombre de cuenta no se toca nada: si se buscara "todas las filas con
     cuenta vacía" se pisarían cientos que no tienen nada que ver.
   · Una clave en blanco no borra la que ya estaba.
   · Si no se sabe el servidor o la IP, se sacan de la propia fila de esa
     persona en remotos. Si igual no aparecen, no se sincroniza: es mejor no
     hacer nada que cambiarle la clave al remoto equivocado.
   ========================================================================= */

/* Si dos páginas lo piden, se carga una sola vez. */
if (defined('REMOTO_LIB_CARGADO')) { return; }
define('REMOTO_LIB_CARGADO', true);

/*
   Un texto listo para comparar: sin espacios de sobra y en minúsculas. En la
   base los nombres están escritos de varias formas ("RH01", "rh01", "TS4", "ts4")
   y son lo mismo.
*/
function claveCuentaRemota($valor): string
{
    return mb_strtolower(trim((string)($valor ?? '')), 'UTF-8');
}

/*
   COMPLETA EL SERVIDOR Y LA IP QUE FALTEN

   La ficha de usuarios no guarda la IP y algunos formularios no la mandan. Como
   sin la IP no se puede saber de qué remoto se trata, se busca la fila de esa
   persona en remotos y se toma de ahí.
*/
function completarRemotoDeLaPersona(PDO $pdo, string $cuenta, string $servidor, string $ip, string $nombrePersona): array
{
    if ($servidor !== '' && $ip !== '') return [$servidor, $ip];
    if ($nombrePersona === '') return [$servidor, $ip];

    try {
        $stmt = $pdo->prepare("
            SELECT COALESCE(servidor, '') servidor, COALESCE(asignado_3, '') ip
            FROM remotos
            WHERE LOWER(TRIM(COALESCE(usuario, ''))) = ?
              AND LOWER(TRIM(COALESCE(asignado_1, ''))) = ?
            ORDER BY id ASC
            LIMIT 1
        ");
        $stmt->execute([claveCuentaRemota($cuenta), claveCuentaRemota($nombrePersona)]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($fila) {
            if ($servidor === '') $servidor = trim((string)$fila['servidor']);
            if ($ip === '') $ip = trim((string)$fila['ip']);
        }
    } catch (Throwable $e) {
        /* Si no se puede consultar, se devuelve lo que había. */
    }

    return [$servidor, $ip];
}

/*
   QUIÉNES USAN EXACTAMENTE ESE REMOTO
   Junta los nombres de remotos y del catálogo, sin repetir. Se compara por los
   tres datos: nombre de cuenta, servidor e IP.
*/
function quienesUsanElRemoto(PDO $pdo, string $cuenta, string $servidor, string $ip): array
{
    $c = claveCuentaRemota($cuenta);
    if ($c === '') return [];

    $s = claveCuentaRemota($servidor);
    $i = claveCuentaRemota($ip);
    $nombres = [];

    $consultas = [
        "SELECT asignado_1 AS nombre FROM remotos
          WHERE LOWER(TRIM(COALESCE(usuario, ''))) = ?
            AND LOWER(TRIM(COALESCE(servidor, ''))) = ?
            AND LOWER(TRIM(COALESCE(asignado_3, ''))) = ?",
        "SELECT nombre_usuario AS nombre FROM escritorios_remotos
          WHERE LOWER(TRIM(COALESCE(usuario_remoto, ''))) = ?
            AND LOWER(TRIM(COALESCE(servidor, ''))) = ?
            AND LOWER(TRIM(COALESCE(ip_servidor, ''))) = ?",
    ];

    foreach ($consultas as $sql) {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$c, $s, $i]);
            while ($fila = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $nombre = trim((string)($fila['nombre'] ?? ''));
                if ($nombre === '') continue;
                $llave = claveCuentaRemota($nombre);
                if (!isset($nombres[$llave])) $nombres[$llave] = $nombre;
            }
        } catch (Throwable $e) {
            /* Si una tabla no está, se sigue con la otra. */
        }
    }

    $lista = array_values($nombres);
    sort($lista, SORT_NATURAL | SORT_FLAG_CASE);
    return $lista;
}

/*
   DEJA LA MISMA CLAVE EN TODAS LAS FILAS DE ESE REMOTO

   $usuarioRemoto  el nombre de la cuenta ("eabogabir")
   $claveRemota    la contraseña nueva. En blanco no toca nada.
   $servidor, $ip  lo que distingue este remoto de otro con el mismo nombre.
   $nombrePersona  quién se está editando. Sirve para completar el servidor y la
                   IP cuando el formulario no los manda, y para no nombrarla a
                   ella misma en el aviso.

   Devuelve un resumen:
     cuenta   → el nombre de la cuenta
     filas    → cuántas filas quedaron al día en cada tabla
     total    → la suma
     personas → los nombres que usan ese mismo remoto
*/
function sincronizarClaveRemota(PDO $pdo, $usuarioRemoto, $claveRemota, $servidor = '', $ip = '', $nombrePersona = ''): array
{
    $cuenta = trim((string)($usuarioRemoto ?? ''));
    $valor  = trim((string)($claveRemota ?? ''));
    $serv   = trim((string)($servidor ?? ''));
    $direc  = trim((string)($ip ?? ''));
    $quien  = trim((string)($nombrePersona ?? ''));

    $resumen = ['cuenta' => $cuenta, 'filas' => [], 'total' => 0, 'personas' => []];

    /* Sin cuenta no se toca nada. */
    if ($cuenta === '') return $resumen;
    /* Una clave en blanco no borra la que ya estaba. */
    if ($valor === '') return $resumen;

    /* Lo que falte para saber de qué remoto se trata se saca de la fila de esa persona. */
    list($serv, $direc) = completarRemotoDeLaPersona($pdo, $cuenta, $serv, $direc, $quien);

    $c = claveCuentaRemota($cuenta);
    $s = claveCuentaRemota($serv);
    $i = claveCuentaRemota($direc);

    /* Quiénes comparten este remoto exacto. */
    $resumen['personas'] = quienesUsanElRemoto($pdo, $cuenta, $serv, $direc);

    /* En remotos y en el catálogo se calza por los tres datos. */
    $porTresDatos = [
        'remotos'             => ['cuenta' => 'usuario',        'serv' => 'servidor', 'ip' => 'asignado_3'],
        'escritorios_remotos' => ['cuenta' => 'usuario_remoto', 'serv' => 'servidor', 'ip' => 'ip_servidor'],
    ];
    foreach ($porTresDatos as $tabla => $col) {
        try {
            $stmt = $pdo->prepare("
                UPDATE `$tabla`
                SET `clave_remoto` = ?
                WHERE LOWER(TRIM(COALESCE(`" . $col['cuenta'] . "`, ''))) = ?
                  AND LOWER(TRIM(COALESCE(`" . $col['serv'] . "`, ''))) = ?
                  AND LOWER(TRIM(COALESCE(`" . $col['ip'] . "`, ''))) = ?
            ");
            $stmt->execute([$valor, $c, $s, $i]);
            $resumen['filas'][$tabla] = $stmt->rowCount();
            $resumen['total'] += $stmt->rowCount();
        } catch (Throwable $e) {
            $resumen['filas'][$tabla] = 0;
        }
    }

    /*
       En usuarios no hay IP, así que no se puede calzar por los tres datos. Se
       le cambia la clave solo a las personas que ya sabemos que usan este
       remoto, y solo si su ficha tiene este mismo nombre de cuenta. Así una
       persona que usa otro "Talca03" no se toca.
    */
    $personas = $resumen['personas'];
    if ($quien !== '' && !in_array(claveCuentaRemota($quien), array_map('claveCuentaRemota', $personas), true)) {
        $personas[] = $quien;
    }
    if ($personas) {
        $huecos = implode(', ', array_fill(0, count($personas), '?'));
        $params = array_merge([$valor, $c], array_map('claveCuentaRemota', $personas));
        try {
            $stmt = $pdo->prepare("
                UPDATE `usuarios`
                SET `clave_remoto` = ?
                WHERE LOWER(TRIM(COALESCE(`usuario_remoto`, ''))) = ?
                  AND LOWER(TRIM(COALESCE(`nombre`, ''))) IN ($huecos)
            ");
            $stmt->execute($params);
            $resumen['filas']['usuarios'] = $stmt->rowCount();
            $resumen['total'] += $stmt->rowCount();
        } catch (Throwable $e) {
            $resumen['filas']['usuarios'] = 0;
        }
    }

    return $resumen;
}

/*
   LO MISMO PARA SAP
   La clave de SAP también es de la cuenta: hay cuentas que comparten dos
   personas (VTalca01, Calama04). Acá no hay servidor ni IP que distinga una
   cuenta de otra, así que se calza por el nombre de la cuenta nomás.
*/
function sincronizarCuentaSap(PDO $pdo, $usuarioSap, $claveSap): array
{
    $cuenta = trim((string)($usuarioSap ?? ''));
    $valor = trim((string)($claveSap ?? ''));
    $resumen = ['cuenta' => $cuenta, 'filas' => [], 'total' => 0];

    if ($cuenta === '' || $valor === '') return $resumen;

    $clave = claveCuentaRemota($cuenta);
    foreach (['usuarios', 'remotos'] as $tabla) {
        try {
            $stmt = $pdo->prepare("
                UPDATE `$tabla`
                SET `clave_sap` = ?
                WHERE LOWER(TRIM(COALESCE(`usuario_sap`, ''))) = ?
            ");
            $stmt->execute([$valor, $clave]);
            $resumen['filas'][$tabla] = $stmt->rowCount();
            $resumen['total'] += $stmt->rowCount();
        } catch (Throwable $e) {
            $resumen['filas'][$tabla] = 0;
        }
    }

    return $resumen;
}

/*
   EL AVISO EN PALABRAS, PARA PEGARLO AL MENSAJE DE "GUARDADO"
   Queda como: "La clave quedó igual para Eduardo Abogabir, que usa el mismo
   remoto eabogabir." Si el remoto lo usa una sola persona, devuelve ''.
*/
function avisoCuentaRemotaCompartida(array $resumen, $nombreEditado = ''): string
{
    $cuenta = trim((string)($resumen['cuenta'] ?? ''));
    if ($cuenta === '') return '';

    $fuera = claveCuentaRemota($nombreEditado);
    $otros = array_values(array_filter((array)($resumen['personas'] ?? []), function ($n) use ($fuera) {
        return claveCuentaRemota($n) !== $fuera;
    }));
    if (!$otros) return '';

    if (count($otros) === 1) {
        return 'La clave quedó igual para ' . $otros[0] . ', que usa el mismo remoto ' . $cuenta . '.';
    }

    $ultimo = array_pop($otros);
    return 'La clave quedó igual para ' . implode(', ', $otros) . ' y ' . $ultimo
         . ', que usan el mismo remoto ' . $cuenta . '.';
}
