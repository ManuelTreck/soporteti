<?php
require_once __DIR__ . '/conexion.php';

header('Content-Type: application/json; charset=utf-8');

function limpio($v) {
    $v = trim((string)($v ?? ''));
    if (strtoupper($v) === 'NULL') return '';
    return $v;
}

try {
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new Exception('No se encontró $pdo en conexion.php');
    }

    /*
        Para firmas:
        - Usar usuarios.nombre
        - Mostrar solo usuarios NO bloqueados
        - NO tomar en cuenta f_desvinculado
    */
    $sql = "
        SELECT
            nombre,
            cargo,
            area,
            sucursal,
            correo,
            celular,
            anexo,
            bloqueado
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

    $stmt = $pdo->query($sql);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $data = [];
    $contador = 1;

    foreach ($rows as $row) {
        $data[] = [
            'id' => $contador++,
            'Nombre' => limpio($row['nombre'] ?? ''),
            'Cargo' => limpio($row['cargo'] ?? ''),
            'Area' => limpio($row['area'] ?? ''),
            'Sucursal' => limpio($row['sucursal'] ?? ''),
            'Email' => limpio($row['correo'] ?? ''),
            'Celular' => limpio($row['celular'] ?? ''),
            'Anexo' => limpio($row['anexo'] ?? '')
        ];
    }

    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'error' => true,
        'message' => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}