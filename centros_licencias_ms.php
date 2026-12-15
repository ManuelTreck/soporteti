<?php
/*
   LOS CENTROS DE COSTO DE LAS LICENCIAS, PARA MIRARLOS Y ARREGLARLOS

   El centro de costo sale de la planilla que manda Recursos Humanos, cruzada
   por el correo. Esa planilla no llega a todos, y los que no estan en ella caen
   en "Sin centro de costo" al sacar el Excel. Casi siempre son tres casos:

     - un buzon que no es de una persona (admin@, reclamos@, no-reply@),
     - el segundo correo de alguien que SI tiene centro,
     - alguien que entro despues de la ultima planilla.

   Aca salen todos los de la factura del mes que van por centro de costo
   —Casa Matriz y Sala de Ventas— con el centro que tienen, y se puede escribir
   el que falta. Queda guardado por correo, asi que el mes siguiente ya viene
   resuelto y no hay que volver a escribirlo.

   Uso:
     GET  ?periodo_id=<id>                      -> la lista
     POST accion=guardar&centros=<json>         -> guarda lo escrito
*/
require 'conexion.php';
require 'auth.php';
require_once 'licencias_ms_lib.php';

header('Content-Type: application/json; charset=UTF-8');

function responderCentrosLic(array $datos, int $codigo = 200): void {
    http_response_code($codigo);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!function_exists('esAdmin') || !esAdmin()) {
    responderCentrosLic(['ok' => false, 'error' => 'Necesitas permisos de administrador.'], 403);
}

try {
    asegurarTablasLicenciasMs($pdo);

    /* ---------- Guardar lo que se escribio ---------- */
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $filas = json_decode((string)($_POST['centros'] ?? '[]'), true);
        if (!is_array($filas)) $filas = [];
        $res = guardarCentrosAManoLicenciasMs($pdo, $filas);
        responderCentrosLic(['ok' => true] + $res);
    }

    /* ---------- La lista ---------- */
    $periodoId = (int)($_GET['periodo_id'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM licencias_ms_periodos WHERE id = ?");
    $st->execute([$periodoId]);
    $periodo = $st->fetch(PDO::FETCH_ASSOC);
    if (!$periodo) {
        responderCentrosLic(['ok' => false, 'error' => 'No se encontró ese mes.'], 404);
    }

    $catalogo  = catalogoLicenciasMs($pdo);
    $centros   = centroDeCorreoLicenciasMs($pdo);
    $usuarios  = detallePorUsuarioLicenciasMs(
        lineasGuardadasLicenciasMs($pdo, $periodoId),
        desgloseGuardadoLicenciasMs($pdo, $periodoId),
        $catalogo,
        $centros
    );

    /* De dónde salió cada centro: de la planilla de RRHH o escrito a mano. */
    $origenDe = [];
    foreach ($pdo->query("SELECT upn, origen FROM licencias_ms_centros") as $o) {
        $origenDe[mb_strtolower(trim((string)$o['upn']), 'UTF-8')] = (string)$o['origen'];
    }

    /* Una fila por persona, no por licencia: el centro se le pone a la persona.
       Los tipos de licencia se juntan en una sola celda para poder mirarlos. */
    $sucursales = sucursalesConCentroLicenciasMs();
    $porCorreo  = [];
    foreach ($usuarios as $u) {
        if (!entraEnElCorteDeCentrosLicMs($u, $sucursales)) continue;
        $correo = mb_strtolower(trim((string)($u['upn'] ?? '')), 'UTF-8');
        if ($correo === '') continue;

        if (!isset($porCorreo[$correo])) {
            $porCorreo[$correo] = [
                'correo'    => $correo,
                'nombre'    => trim((string)($u['nombre'] ?? '')),
                'sucursal'  => trim((string)($u['sucursal'] ?? '')),
                'centro'    => trim((string)($u['centro_costo'] ?? '')),
                'origen'    => $origenDe[$correo] ?? '',
                'licencias' => [],
                'valor'     => 0.0,
            ];
        }
        $tipo = trim((string)($u['tipo'] ?? ''));
        if ($tipo !== '') $porCorreo[$correo]['licencias'][] = $tipo;
        $porCorreo[$correo]['valor'] += (float)($u['valor'] ?? 0);
    }

    /* Los que no tienen centro van primero: son los que hay que arreglar. */
    uasort($porCorreo, function ($a, $b) {
        $aSin = $a['centro'] === '' ? 0 : 1;
        $bSin = $b['centro'] === '' ? 0 : 1;
        if ($aSin !== $bSin) return $aSin - $bSin;
        $c = strcasecmp($a['centro'], $b['centro']);
        if ($c !== 0) return $c;
        return strcasecmp($a['nombre'] !== '' ? $a['nombre'] : $a['correo'],
                          $b['nombre'] !== '' ? $b['nombre'] : $b['correo']);
    });

    $lista = [];
    $sinCentro = 0;
    foreach ($porCorreo as $p) {
        $p['licencias'] = implode(' + ', $p['licencias']);
        $p['valor'] = (int)round($p['valor']);
        if ($p['centro'] === '') $sinCentro++;
        $lista[] = $p;
    }

    responderCentrosLic([
        'ok'         => true,
        'periodo'    => (string)($periodo['periodo'] ?? ''),
        'sucursales' => $sucursales,
        'personas'   => $lista,
        'sin_centro' => $sinCentro,
        'conocidos'  => array_keys(centrosConocidosLicenciasMs($pdo)),
    ]);
} catch (Throwable $e) {
    responderCentrosLic(['ok' => false, 'error' => 'No se pudo leer: ' . $e->getMessage()], 500);
}
