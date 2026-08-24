<?php
require 'conexion.php';

$q = trim((string)($_GET['q'] ?? ''));
$scope = trim((string)($_GET['scope'] ?? 'usuarios'));
$resultados = [];

// Deja el texto en minúsculas, sin tildes ni signos, para comparar sin importar
// cómo se escriba (Pérez / perez / PEREZ).
function buscarNormalizarTexto($valor) {
    $txt = mb_strtolower(trim((string)$valor), 'UTF-8');
    $txt = strtr($txt, [
        'á'=>'a','à'=>'a','ä'=>'a','â'=>'a','ã'=>'a',
        'é'=>'e','è'=>'e','ë'=>'e','ê'=>'e',
        'í'=>'i','ì'=>'i','ï'=>'i','î'=>'i',
        'ó'=>'o','ò'=>'o','ö'=>'o','ô'=>'o','õ'=>'o',
        'ú'=>'u','ù'=>'u','ü'=>'u','û'=>'u',
        'ñ'=>'n','ç'=>'c'
    ]);
    $txt = preg_replace('/[^a-z0-9 ]+/', ' ', $txt);
    return trim(preg_replace('/\s+/', ' ', $txt));
}

// Distancia máxima de tipeo permitida según el largo de la palabra buscada.
function buscarToleranciaTipeo($palabra) {
    $largo = mb_strlen($palabra);
    if ($largo <= 3) return 0;
    if ($largo <= 6) return 1;
    return 2;
}

if (mb_strlen($q) >= 2) {
    $qNorm = buscarNormalizarTexto($q);
    $tokens = array_values(array_filter(explode(' ', $qNorm), function($t) { return $t !== ''; }));
    if (!$tokens) $tokens = [$qNorm];
    $tokens = array_slice($tokens, 0, 4);

    // ¿Lo escrito corresponde al nombre de una sucursal? (ej: "casa matriz", "quilicura")
    // En ese caso se listan TODOS los usuarios de esa sucursal, ordenados de la A a la Z.
    $sucursalBuscada = '';
    try {
        $sucursalesBd = $pdo->query("
            SELECT DISTINCT sucursal
            FROM usuarios
            WHERE TRIM(COALESCE(sucursal, '')) <> ''
              AND (bloqueado IS NULL OR LOWER(TRIM(bloqueado)) != 'si')
        ")->fetchAll(PDO::FETCH_COLUMN);

        foreach ($sucursalesBd as $sucursalBd) {
            $sucNorm = buscarNormalizarTexto($sucursalBd);
            if ($sucNorm === '') continue;
            // Coincide si se escribió la sucursal completa o el comienzo de su nombre.
            if ($sucNorm === $qNorm || (mb_strlen($qNorm) >= 3 && strpos($sucNorm, $qNorm) === 0)) {
                $sucursalBuscada = $sucursalBd;
                break;
            }
        }
    } catch (Throwable $e) {
        $sucursalBuscada = '';
    }

    if ($sucursalBuscada !== '') {
        // Listado completo de la sucursal, estrictamente alfabético.
        $stmt = $pdo->prepare("
            SELECT rut, nombre, sucursal, cargo, correo
            FROM usuarios
            WHERE sucursal = ?
              AND (bloqueado IS NULL OR LOWER(TRIM(bloqueado)) != 'si')
            ORDER BY nombre ASC
            LIMIT 300
        ");
        $stmt->execute([$sucursalBuscada]);
        $usuarios = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        // Cada palabra escrita debe aparecer en algún campo del usuario.
        // Así "perez" encuentra por apellido y "juan perez" o "perez juan" también.
        $condiciones = [];
        $params = [];
        foreach ($tokens as $token) {
            $like = '%' . $token . '%';
            $condiciones[] = '(nombre LIKE ? OR rut LIKE ? OR correo LIKE ? OR sucursal LIKE ? OR cargo LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like);
        }

        $empiezaCon = $tokens[0] . '%';
        $contieneTodo = '%' . $qNorm . '%';
        array_push($params, $empiezaCon, $contieneTodo, $empiezaCon);

        $stmt = $pdo->prepare("
            SELECT rut, nombre, sucursal, cargo, correo
            FROM usuarios
            WHERE (" . implode(' AND ', $condiciones) . ")
              AND (bloqueado IS NULL OR LOWER(TRIM(bloqueado)) != 'si')
            ORDER BY
                CASE
                    WHEN nombre LIKE ? THEN 0
                    WHEN nombre LIKE ? THEN 1
                    WHEN rut LIKE ? THEN 2
                    ELSE 3
                END,
                nombre ASC
            LIMIT 12
        ");
        $stmt->execute($params);
        $usuarios = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Si hay pocos resultados, se busca tolerando errores de tipeo
    // (una o dos letras cambiadas, faltantes o de más).
    // No aplica cuando se pidió una sucursal completa: ahí el listado ya es el correcto.
    if ($sucursalBuscada === '' && count($usuarios) < 8) {
        $tokensFuzzy = array_values(array_filter($tokens, function($t) {
            return mb_strlen($t) >= 4 && !ctype_digit($t);
        }));

        if ($tokensFuzzy) {
            try {
                $rutsYaEncontrados = [];
                foreach ($usuarios as $u) {
                    $rutsYaEncontrados[(string)($u['rut'] ?? '')] = true;
                }

                $todos = $pdo->query("
                    SELECT rut, nombre, sucursal, cargo, correo
                    FROM usuarios
                    WHERE (bloqueado IS NULL OR LOWER(TRIM(bloqueado)) != 'si')
                ")->fetchAll(PDO::FETCH_ASSOC);

                $aproximados = [];
                foreach ($todos as $usuario) {
                    if (isset($rutsYaEncontrados[(string)($usuario['rut'] ?? '')])) continue;

                    $nombreNorm = buscarNormalizarTexto($usuario['nombre'] ?? '');
                    if ($nombreNorm === '') continue;
                    $palabrasNombre = explode(' ', $nombreNorm);

                    $puntaje = 0;
                    $coincideTodo = true;
                    foreach ($tokensFuzzy as $token) {
                        $mejor = PHP_INT_MAX;
                        foreach ($palabrasNombre as $palabra) {
                            if ($palabra === '') continue;
                            $distancia = levenshtein($token, $palabra);
                            // También compara contra el inicio de la palabra,
                            // para que "cristi" encuentre "Cristian".
                            $prefijo = mb_substr($palabra, 0, mb_strlen($token));
                            $distancia = min($distancia, levenshtein($token, $prefijo));
                            if ($distancia < $mejor) $mejor = $distancia;
                        }
                        if ($mejor > buscarToleranciaTipeo($token)) {
                            $coincideTodo = false;
                            break;
                        }
                        $puntaje += $mejor;
                    }

                    if ($coincideTodo) {
                        $usuario['_puntaje'] = $puntaje;
                        $aproximados[] = $usuario;
                    }
                }

                usort($aproximados, function($a, $b) {
                    if ($a['_puntaje'] === $b['_puntaje']) {
                        return strcasecmp((string)$a['nombre'], (string)$b['nombre']);
                    }
                    return $a['_puntaje'] <=> $b['_puntaje'];
                });

                foreach (array_slice($aproximados, 0, 8) as $aprox) {
                    unset($aprox['_puntaje']);
                    $usuarios[] = $aprox;
                }
            } catch (Throwable $e) {
                // Si falla la búsqueda aproximada, se mantienen los resultados exactos.
            }
        }
    }

    // En modo sucursal se entrega el listado completo; en el resto, los 12 mejores.
    if ($sucursalBuscada === '') {
        $usuarios = array_slice($usuarios, 0, 12);
    }

    if ($scope !== 'global') {
        $resultados = $usuarios;
    } else {
        // El buscador del inicio muestra solamente usuarios.
        foreach ($usuarios as $u) {
            $u['tipo'] = 'usuario';
            $u['titulo'] = $u['nombre'] ?? 'Sin nombre';
            $u['subtitulo'] = trim(($u['sucursal'] ?? 'Sin sucursal') . ' · ' . ($u['cargo'] ?? 'Sin cargo'));
            $u['url'] = 'mapa.php?rut=' . rawurlencode((string)($u['rut'] ?? ''));
            $resultados[] = $u;
        }
    }
}

header('Content-Type: application/json');
echo json_encode($resultados);
